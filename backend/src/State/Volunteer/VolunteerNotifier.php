<?php

declare(strict_types=1);

namespace App\State\Volunteer;

use App\Account\Mail\MailOutcome;
use App\Account\Mail\MailTemplate;
use App\Account\Mail\SiteLinks;
use App\Account\Mail\TransactionalMailer;
use App\Domain\Event\EventLifecycle;
use App\Domain\Volunteer\Period;
use App\Entity\Enum\SignedLinkPurpose;
use App\Entity\Event;
use App\Entity\ShiftAssignment;
use App\Entity\ShiftWish;
use App\Entity\SignedLink;
use App\Entity\User;
use App\Entity\Volunteer;
use App\Entity\VolunteerRequest;
use App\Security\RateLimit\RateLimitGuard;
use App\Security\SignedLink\SignedLinks;
use App\State\Event\EventAccess;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * E-mails du bénévolat (NOTIF-02, NOTIF-05, NOTIF-06, NOTIF-09), à appeler **après** la transaction.
 *
 * Deux destinataires possibles pour une même fiche :
 *  - rattachée à un compte : e-mail détaillé (`<clé>`), vers « Mon bénévolat » ;
 *  - sans compte : e-mail neutre (`<clé>_guest`) ne portant que des noms d'objets (SEC-29), avec un
 *    lien de gestion signé (BEN-02). Un lien neuf remplace le précédent (SEC-17) ; si l'envoi n'a
 *    pas lieu (plafond, adresse bloquée, démonstration), le lien précédent est conservé.
 */
final readonly class VolunteerNotifier
{
    public const string DOMAIN = 'emails_volunteer';
    /** Page du site qui lit un lien signé de candidature. */
    public const string LINK_MANAGE = 'link/volunteering';
    public const string LINK_CONFIRM = 'link/volunteering-confirm';
    public const string ACCOUNT_PAGE = 'account/volunteering';

    public function __construct(
        private EntityManagerInterface $em,
        private TransactionalMailer $mailer,
        private SignedLinks $links,
        private SiteLinks $site,
        private EventAccess $events,
        private RateLimitGuard $rateLimit,
        private ClockInterface $clock,
    ) {
    }

    // ---- Vers la personne ----

    /** NOTIF-02 : lien de confirmation, 7 jours, usage unique. */
    public function confirmation(Volunteer $volunteer): MailOutcome
    {
        \assert(null !== $volunteer->emailCanonical && null !== $volunteer->confirmBefore);
        $token = $this->links->issue($volunteer, SignedLinkPurpose::Confirm, $volunteer->confirmBefore);

        return $this->mailer->toUnverifiedAddress($volunteer->emailCanonical, $volunteer->locale, new MailTemplate('application_confirm', ['event' => $volunteer->event->name], $this->site->page($volunteer->locale, self::LINK_CONFIRM, $token), self::DOMAIN));
    }

    /**
     * BEN-03 : l'adresse a déjà une candidature en cours — le lien de gestion est renvoyé, une fois
     * par heure au plus ; la réponse à l'écran, elle, ne change pas.
     */
    public function alreadyApplied(Volunteer $volunteer): void
    {
        if ($this->rateLimit->tryConsume('manage_link_resend', $volunteer->id->toRfc4122())) {
            $this->tell($volunteer, 'application_exists', ['event' => $volunteer->event->name]);
        }
    }

    /**
     * Candidature confirmée, acceptée, refusée, remise en attente (`application_<état>`).
     */
    public function application(Volunteer $volunteer, string $key, ?string $message = null): void
    {
        $this->tell($volunteer, $key, ['event' => $volunteer->event->name, 'message' => $message ?? '—']);
    }

    /** NOTIF-05 : affectation créée, modifiée ou retirée. */
    public function assignment(ShiftAssignment $assignment, string $key): void
    {
        $shift = $assignment->shift;
        if ($shift->endsAt <= $this->clock->now()) {
            return;
        }
        $this->tell($assignment->volunteer, $key, [
            'object' => $shift->post->name,
            'event' => $shift->event->name,
            'when' => VolunteerView::when($shift->startsAt, $shift->endsAt, $shift->event),
        ]);
    }

    public function wishDeclined(ShiftWish $wish, ?string $message): void
    {
        $event = $wish->volunteer->event;
        $this->tell($wish->volunteer, 'wish_declined', [
            'object' => $wish->post->name,
            'event' => $event->name,
            'when' => VolunteerView::when($wish->startsAt, $wish->endsAt, $event),
            'message' => $message ?? '—',
        ]);
    }

    /** NOTIF-09 : fiche créée à la main ; le lien permet de la rattacher ou d'en demander la suppression. */
    public function manualSheet(Volunteer $volunteer): void
    {
        $this->tell($volunteer, 'manual_sheet', ['event' => $volunteer->event->name]);
    }

    // ---- Vers l'animateur ----

    /** NOTIF-09 : demande de bénévoles traitée. */
    public function requestDecided(VolunteerRequest $request, bool $accepted): void
    {
        $user = $request->requestedBy;
        if (null === $user || !$user->isActive()) {
            return;
        }
        $this->mailer->toAccount($user, new MailTemplate($accepted ? 'volunteer_request_accepted' : 'volunteer_request_declined', [
            'session' => $request->session->title,
            'event' => $request->session->event->name,
            'message' => $request->decisionMessage ?? '—',
        ], null, self::DOMAIN));
    }

    // ---- Vers les gestionnaires ----

    /** NOTIF-06 : un désistement à moins de 24 h du créneau part sans attendre le résumé. */
    public function urgentResignation(ShiftAssignment $assignment): void
    {
        $shift = $assignment->shift;
        $this->managers($shift->event, 'resignation_urgent', [
            'volunteer' => $assignment->volunteer->name,
            'object' => $shift->post->name,
            'event' => $shift->event->name,
            'when' => VolunteerView::when($shift->startsAt, $shift->endsAt, $shift->event),
        ]);
    }

    public function isUrgent(ShiftAssignment $assignment): bool
    {
        return Period::isUrgentResignation($assignment->shift->startsAt, $assignment->shift->endsAt, $this->clock->now());
    }

    /** BEN-05 : le badge d'une personne acceptée qui change de nom est à vérifier. */
    public function renamed(Volunteer $volunteer, string $previousName): void
    {
        if ($this->rateLimit->tryConsume('manager_digest_event', 'renamed-'.$volunteer->id->toRfc4122())) {
            $this->managers($volunteer->event, 'volunteer_renamed', ['volunteer' => $volunteer->name, 'previous' => $previousName, 'event' => $volunteer->event->name]);
        }
    }

    /** BENO-08 : la personne demande la suppression de sa fiche. */
    public function deletionRequested(Volunteer $volunteer): void
    {
        $this->managers($volunteer->event, 'deletion_requested', ['volunteer' => $volunteer->name, 'event' => $volunteer->event->name]);
    }

    /**
     * @param array<string, string> $parameters
     */
    public function managers(Event $event, string $key, array $parameters, ?User $except = null): void
    {
        foreach ($this->events->managers($event) as $manager) {
            $user = $manager->user;
            if ($user->isActive() && true !== $except?->getId()->equals($user->getId())) {
                $this->mailer->toAccount($user, new MailTemplate($key, $parameters, null, self::DOMAIN));
            }
        }
    }

    /**
     * Lien de gestion valable jusqu'à la fin de l'évènement (annexe A).
     */
    public function manageLink(Volunteer $volunteer): ?string
    {
        $event = $volunteer->event;
        if (EventLifecycle::isFinished($event->endsAt, $this->clock->now())) {
            return null;
        }

        return $this->links->issue($volunteer, SignedLinkPurpose::Manage, $event->endsAt);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function tell(Volunteer $volunteer, string $key, array $parameters): void
    {
        $user = $volunteer->user;
        if (null !== $user) {
            if ($user->isActive()) {
                $this->mailer->toAccount($user, new MailTemplate($key, $parameters, $this->site->page($user->getLocale(), self::ACCOUNT_PAGE), self::DOMAIN));
            }

            return;
        }
        if (null === $volunteer->emailCanonical) {
            return;
        }

        $previous = $this->em->getRepository(SignedLink::class)->findBy(['volunteer' => $volunteer, 'purpose' => SignedLinkPurpose::Manage, 'revokedAt' => null]);
        $token = $this->manageLink($volunteer);
        if (null === $token) {
            return;
        }
        $outcome = $this->mailer->toUnverifiedAddress(
            $volunteer->emailCanonical,
            $volunteer->locale,
            new MailTemplate($key.'_guest', array_intersect_key($parameters, array_flip(MailTemplate::UNVERIFIED_PARAMETERS)), $this->site->page($volunteer->locale, self::LINK_MANAGE, $token), self::DOMAIN),
        );
        if (!$outcome->sent() && [] !== $previous) {
            $this->links->revoke($volunteer, SignedLinkPurpose::Manage, false);
            foreach ($previous as $link) {
                $link->revokedAt = null;
            }
            $this->em->flush();
        }
    }
}

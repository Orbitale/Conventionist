<?php

declare(strict_types=1);

namespace App\State\Registration;

use App\Account\Mail\MailOutcome;
use App\Account\Mail\MailTemplate;
use App\Account\Mail\SiteLinks;
use App\Account\Mail\TransactionalMailer;
use App\Entity\Enum\SignedLinkPurpose;
use App\Entity\Registration;
use App\Entity\Session;
use App\Entity\SignedLink;
use App\Entity\User;
use App\Security\RateLimit\RateLimitGuard;
use App\Security\SignedLink\SignedLinks;
use App\Security\Token\SecretKey;
use App\State\Schedule\ScheduleReader;
use Doctrine\ORM\EntityManagerInterface;

/**
 * E-mails aux inscrits (NOTIF-02, NOTIF-04, NOTIF-09, INS-10).
 *
 *  - Un **compte** reçoit horaire, emplacement et motif, avec un lien vers « Mes inscriptions ».
 *  - Une **adresse sans compte** ne reçoit que les noms de la séance et de l'évènement, et un lien
 *    signé (SEC-29) : gabarits au suffixe `_link`. Le motif saisi par l'organisation n'y figure pas.
 */
final readonly class RegistrationMailer
{
    public const string DOMAIN = 'emails_registration';
    /** Pages du site (à créer côté interface) : jeton dans le fragment, action explicite (SEC-13). */
    public const string CONFIRM_PAGE = 'link/registration-confirm';
    public const string MANAGE_PAGE = 'link/registration';
    public const string ACCOUNT_PAGE = 'account/registrations';

    public function __construct(
        private TransactionalMailer $mailer,
        private SiteLinks $site,
        private SignedLinks $links,
        private RateLimitGuard $rateLimit,
        private ScheduleReader $reader,
        private EntityManagerInterface $em,
        private SecretKey $secretKey,
    ) {
    }

    /**
     * Demande sans compte : lien de confirmation (15 minutes de places retenues).
     */
    public function confirmation(Registration $registration, #[\SensitiveParameter] string $token): MailOutcome
    {
        return $this->toAddress((string) $registration->emailCanonical, $registration->locale, 'confirm_registration_link', $registration->session, $this->site->page($registration->locale, self::CONFIRM_PAGE, $token));
    }

    /**
     * Inscription confirmée : avec lien de gestion sans compte.
     */
    public function confirmed(Registration $registration, #[\SensitiveParameter] ?string $manageToken = null): void
    {
        if (null !== $registration->user) {
            $this->toUser($registration->user, 'registration_confirmed', $registration->session);
        } elseif (null !== $registration->emailCanonical && null !== $manageToken) {
            $this->toAddress($registration->emailCanonical, $registration->locale, 'registration_confirmed_link', $registration->session, $this->site->page($registration->locale, self::MANAGE_PAGE, $manageToken));
        }
    }

    /**
     * Tentative sur une adresse déjà inscrite (INS-04) : l'accès à l'existante ne passe que par
     * l'adresse, au plus une fois par heure et par inscription.
     */
    public function alreadyRegistered(Registration $registration): void
    {
        if (null === $registration->user) {
            $this->manageLink($registration, 'already_registered_link');
        } elseif ($this->mayResend($registration->user->getEmail(), $registration->id->toRfc4122())) {
            $this->toUser($registration->user, 'already_registered', $registration->session);
        }
    }

    /**
     * Renvoie un **nouveau** lien de gestion. L'ancien n'est révoqué que si l'e-mail est parti : un
     * envoi refusé (plafond, adresse bloquée) ne retire pas à la personne son seul accès.
     *
     * @return string|null lien de démonstration (SEC-19), nul hors démonstration
     */
    public function manageLink(Registration $registration, string $key = 'manage_link', ?string $locale = null): ?string
    {
        $locale ??= $registration->locale;
        $email = $registration->emailCanonical;
        if (null === $email || !$this->mayResend($email, $registration->id->toRfc4122())) {
            return null;
        }
        $previous = $this->em->getRepository(SignedLink::class)->findBy(['registration' => $registration, 'purpose' => SignedLinkPurpose::Manage, 'revokedAt' => null]);
        $token = $this->links->issue($registration, SignedLinkPurpose::Manage, $registration->session->endsAt);
        $outcome = $this->toAddress($email, $locale, $key, $registration->session, $this->site->page($locale, self::MANAGE_PAGE, $token));
        if (\in_array($outcome->status, [MailOutcome::BLOCKED, MailOutcome::RATE_LIMITED], true)) {
            $this->links->revoke($registration, SignedLinkPurpose::Manage, false);
            foreach ($previous as $link) {
                $link->revokedAt = null;
            }
            $this->em->flush();
        }

        return $outcome->demoLink;
    }

    /**
     * Demande refusée sans le dire à l'écran : plafond par personne atteint (INS-11).
     */
    public function limitReached(Session $session, string $email, string $locale): void
    {
        $this->toAddress($email, $locale, 'registration_limit_link', $session);
    }

    /**
     * « Retrouver mes inscriptions » (INS-10) pour l'adresse d'un compte : ses inscriptions sont
     * dans son espace.
     */
    public function accountReminder(User $user, Session $session): void
    {
        if ($this->mayResend($user->getEmail(), 'account')) {
            $this->toUser($user, 'find_in_account', $session);
        }
    }

    /**
     * Annulation, déplacement : `$key` et sa variante `<clé>_link`.
     */
    public function notify(Registration $registration, string $key, ?string $reason): void
    {
        if (null !== $registration->user) {
            $this->toUser($registration->user, $key, $registration->session, $reason);
        } elseif (null !== $registration->emailCanonical) {
            $this->toAddress($registration->emailCanonical, $registration->locale, $key.'_link', $registration->session);
        }
    }

    private function toUser(User $user, string $key, Session $session, ?string $reason = null): void
    {
        if (!$user->isActive()) {
            return;
        }
        $this->mailer->toAccount($user, new MailTemplate($key, [
            'session' => $session->title,
            'event' => $session->event->name,
            'when' => $session->startsAt->setTimezone(new \DateTimeZone($session->event->timezone))->format('Y-m-d H:i'),
            'location' => $this->reader->fullName($session->location),
            'reason' => $reason ?? '—',
        ], $this->site->page($user->getLocale(), self::ACCOUNT_PAGE), self::DOMAIN));
    }

    private function toAddress(string $email, string $locale, string $key, Session $session, #[\SensitiveParameter] ?string $link = null): MailOutcome
    {
        return $this->mailer->toUnverifiedAddress($email, $locale, new MailTemplate($key, ['session' => $session->title, 'event' => $session->event->name], $link, self::DOMAIN));
    }

    private function mayResend(string $email, string $object): bool
    {
        return $this->rateLimit->tryConsume('manage_link_resend', $this->secretKey->fingerprint('manage-link-resend', $email.'|'.$object));
    }
}

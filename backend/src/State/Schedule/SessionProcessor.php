<?php

declare(strict_types=1);

namespace App\State\Schedule;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Account\Invitation\InvitationManager;
use App\ApiResource\Common\VersionInput;
use App\ApiResource\Schedule\CancelSessionInput;
use App\ApiResource\Schedule\CreateOrganizationSessionInput;
use App\ApiResource\Schedule\MoveSessionInput;
use App\ApiResource\Schedule\PlaceOrganizationActivityInput;
use App\ApiResource\Schedule\SessionBulkResult;
use App\ApiResource\Schedule\SessionForHost;
use App\ApiResource\Schedule\SessionForManager;
use App\ApiResource\Schedule\SessionSelectionInput;
use App\ApiResource\Schedule\UpdateSessionSettingsInput;
use App\Domain\Event\Audit\EventAudit;
use App\Domain\Schedule\Seats;
use App\Entity\Activity;
use App\Entity\Enum\RegistrationStatus;
use App\Entity\Enum\SessionAccess;
use App\Entity\Enum\SessionStatus;
use App\Entity\Event;
use App\Entity\Registration;
use App\Entity\Session;
use App\Entity\TimeSlot;
use App\Security\Http\ApiProblemException;
use App\Security\Http\Violations;
use App\Security\Session\CurrentSession;
use App\State\Event\Api;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Écritures sur les séances (PROG-05 à PROG-09) : placement d'une activité de l'organisation,
 * réglages, ouverture et fermeture des inscriptions (gestionnaire ou animateur validé),
 * déplacement, annulation. Placement et déplacement passent par `SessionPlacement`.
 *
 * @implements ProcessorInterface<mixed, SessionForManager|SessionForHost|SessionBulkResult>
 */
final readonly class SessionProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private ScheduleReader $reader,
        private ScheduleView $view,
        private SessionPlacement $placement,
        private SessionChanges $changes,
        private CurrentSession $session,
        private InvitationManager $invitations,
        private EventAudit $audit,
        private ClockInterface $clock,
        #[Autowire(service: 'html_sanitizer.sanitizer.app.rich_text_sanitizer')]
        private HtmlSanitizerInterface $sanitizer,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): SessionForManager|SessionForHost|SessionBulkResult
    {
        $id = Api::operationId($operation);
        $uuid = Api::uuid($uriVariables['id'] ?? null) ?? throw Api::notFound();

        return Api::transaction($this->em, function () use ($id, $uuid, $data): SessionForManager|SessionForHost|SessionBulkResult {
            if ($data instanceof SessionSelectionInput) {
                $event = $this->em->find(Event::class, $uuid) ?? throw Api::notFound();
                $this->placement->lock($event);

                return $this->openSelection($event, $data);
            }
            if ($data instanceof CreateOrganizationSessionInput) {
                return $this->view->sessionForManager($this->createOrganizationSession($this->em->find(TimeSlot::class, $uuid) ?? throw Api::notFound(), $data));
            }
            if ($data instanceof PlaceOrganizationActivityInput) {
                return $this->view->sessionForManager($this->placeOrganizationActivity($this->em->find(TimeSlot::class, $uuid) ?? throw Api::notFound(), $data));
            }

            $session = $this->em->find(Session::class, $uuid) ?? throw Api::notFound();
            $this->placement->lockSession($session);
            if ($data instanceof UpdateSessionSettingsInput || $data instanceof MoveSessionInput || $data instanceof CancelSessionInput || $data instanceof VersionInput) {
                Api::checkVersion($session->version, $data->version);
            }
            match (true) {
                $data instanceof UpdateSessionSettingsInput => $this->settings($session, $data),
                $data instanceof MoveSessionInput => $this->move($session, $data),
                $data instanceof CancelSessionInput => $this->cancel($session, $data),
                'openSessionRegistrations' === $id => $this->setRegistrationsOpen($session, true),
                'closeSessionRegistrations' === $id => $this->setRegistrationsOpen($session, false),
                default => throw new \LogicException(\sprintf('Opération non prise en charge : %s.', $id)),
            };
            $this->em->flush();

            return $data instanceof VersionInput ? $this->view->sessionForHost($session) : $this->view->sessionForManager($session);
        });
    }

    /**
     * PROG-05 : création rapide d'une activité de l'organisation, rattachée à l'évènement et gérée
     * par ses gestionnaires (qui n'en sont pas animateurs), puis placement sur le créneau.
     */
    private function createOrganizationSession(TimeSlot $slot, CreateOrganizationSessionInput $input): Session
    {
        $this->placement->lockSlot($slot);
        $this->placement->assertEmpty($slot);

        $activity = new Activity(Api::name($input->name), $input->type, $this->clock->now());
        $activity->organizerEvent = $slot->event;
        $activity->description = $this->richText($input->description);
        $activity->audience = self::text($input->audience);
        $activity->hostDisplayName = self::text($input->hostDisplayName);
        $activity->proposable = false;
        $this->em->persist($activity);
        $this->em->flush();

        $session = $this->placement->place($slot, $activity);

        if (null !== $input->inviteHostEmail && '' !== trim($input->inviteHostEmail)) {
            // ROL-04 : l'animateur invité n'existe qu'après acceptation ; même réponse que l'adresse ait un compte ou non.
            $this->invitations->invite($this->session->requireUser(), GuestHostInvitationType::CODE, $activity, $input->inviteHostEmail);
        }

        return $session;
    }

    /**
     * SEC-07 : seule une activité de l'organisation de **cet** évènement se place ainsi ; toute
     * autre (autre évènement, activité d'animateur, inconnue) reçoit la même erreur de validation.
     */
    private function placeOrganizationActivity(TimeSlot $slot, PlaceOrganizationActivityInput $input): Session
    {
        $activity = $this->em->find(Activity::class, $input->activityId);
        if (null === $activity || null === $activity->organizerEvent || !$activity->organizerEvent->id->equals($slot->event->id)) {
            Violations::fail(['activityId' => 'activity.unknown']);
        }

        $this->placement->lockOrganizationActivity($activity);

        return $this->placement->place($slot, $activity);
    }

    /**
     * PROG-06, PROG-07.
     */
    private function settings(Session $session, UpdateSessionSettingsInput $input): void
    {
        $taken = $this->reader->seatsTakenOf($session);
        if (!Seats::capacityAllowed($input->capacity, $taken)) {
            throw ApiProblemException::conflict('capacity_below_taken', 'La jauge ne peut pas descendre sous les places déjà prises.', ['seatsTaken' => $taken]);
        }
        $registrations = $this->reader->registrationCounts([$session])[$session->id->toRfc4122()] ?? 0;
        if ($session->visible && !$input->visible && $registrations > 0 && !$input->confirm) {
            throw ApiProblemException::conflict('confirmation_required', 'Cette séance a des inscrits : confirmez pour la masquer (elle leur reste visible).', ['registrationCount' => $registrations, 'attendeeCount' => $taken]);
        }

        $session->visible = $input->visible;
        $session->access = $input->access;
        // Une séance annulée se masque encore, mais ses inscriptions ne rouvrent jamais.
        $session->registrationsOpen = $input->registrationsOpen && SessionAccess::Registration === $input->access && SessionStatus::Planned === $session->status;
        $session->capacity = $input->capacity;
        $session->maxGroupSize = Seats::groupSize($input->maxGroupSize, $input->capacity);
        $session->attendeeMessage = self::text($input->attendeeMessage);
    }

    /**
     * PROG-08 : vers un autre créneau vide ; les inscriptions sont conservées.
     */
    private function move(Session $session, MoveSessionInput $input): void
    {
        $target = $this->em->find(TimeSlot::class, $input->timeSlotId);
        if (null === $target || !$target->event->id->equals($session->event->id)) {
            // SEC-07 : un créneau d'un autre évènement n'existe pas pour cette séance.
            Violations::fail(['timeSlotId' => 'time_slot.unknown']);
        }
        $this->placement->assertMovable($session);
        if (null !== $session->timeSlot && $session->timeSlot->id->equals($target->id)) {
            return;   // déjà sur ce créneau : rien ne change, personne n'est prévenu
        }
        $this->placement->assertEmpty($target);
        $change = $this->changes->begin($session, $input->notify, self::text($input->reason));
        $change = $this->changes->withShifts($change, $input->linkedShifts, $target->startsAt->getTimestamp() - $session->startsAt->getTimestamp());
        $this->placement->move($session, $target);
        $this->changes->publish($change);
    }

    /**
     * PROG-09 : la séance passe à `annulée` et garde la trace de son horaire et de son emplacement ;
     * son créneau redevient vide (ou est supprimé) ; les inscriptions actives passent à « annulée
     * par l'organisation » ; les liens des créneaux bénévoles disparaissent (BENO-R2).
     */
    private function cancel(Session $session, CancelSessionInput $input): void
    {
        $this->placement->assertMovable($session);
        $now = $this->clock->now();
        $reason = self::text($input->reason);
        $change = $this->changes->withoutLinks($this->changes->begin($session, true, $reason, cancelled: true));

        $slot = $session->timeSlot;
        $session->status = SessionStatus::Cancelled;
        $session->cancellationReason = $reason;
        $session->cancelledAt = $now;
        $session->registrationsOpen = false;
        $session->timeSlot = null;
        $this->em->flush();

        $cancelled = (int) $this->em->createQuery(\sprintf('UPDATE %s r SET r.status = :cancelled, r.cancelledAt = :now, r.cancellationReason = :reason WHERE r.session = :session AND r.status IN (:active)', Registration::class))
            ->setParameters(['cancelled' => RegistrationStatus::CancelledByOrganizer, 'reason' => $reason, 'session' => $session, 'active' => [RegistrationStatus::Pending, RegistrationStatus::Confirmed]])
            ->setParameter('now', $now, Types::DATETIMETZ_IMMUTABLE)
            ->execute();
        if ($input->deleteSlot && null !== $slot) {
            $this->em->remove($slot);
            $this->em->flush();
        }
        $this->audit->log('schedule.session.cancelled', $session->event, $session, ['registrations' => $cancelled, 'slotDeleted' => $input->deleteSlot && null !== $slot]);
        $this->changes->publish($change);
    }

    /**
     * PROG-06, PROP-10 : fermer conserve les inscrits ; ouvrir suppose une séance planifiée
     * d'accès « sur inscription ».
     */
    private function setRegistrationsOpen(Session $session, bool $open): void
    {
        if (SessionStatus::Planned !== $session->status || ($open && SessionAccess::Registration !== $session->access)) {
            throw ApiProblemException::conflict('invalid_state', 'Les inscriptions de cette séance ne peuvent pas être ouvertes.');
        }
        $session->registrationsOpen = $open;
    }

    /**
     * PROG-06 : action groupée. SEC-07 : seules les séances de **cet** évènement, planifiées,
     * d'accès « sur inscription » et fermées sont ouvertes ; toute autre est ignorée, jamais modifiée.
     */
    private function openSelection(Event $event, SessionSelectionInput $input): SessionBulkResult
    {
        $ids = [];
        foreach ($input->sessionIds as $sessionId) {
            $ids[$sessionId->toRfc4122()] = $sessionId;
        }
        if ([] === $ids) {
            return new SessionBulkResult(0);
        }
        /** @var list<Session> $sessions */
        $sessions = $this->em->createQueryBuilder()
            ->select('s')->from(Session::class, 's')
            ->where('s.event = :event AND s.id IN (:ids) AND s.status = :planned AND s.access = :registration AND s.registrationsOpen = false')
            ->setParameter('event', $event)->setParameter('ids', array_map(static fn (Uuid $id): string => $id->toRfc4122(), array_values($ids)))
            ->setParameter('planned', SessionStatus::Planned)->setParameter('registration', SessionAccess::Registration)
            ->getQuery()->getResult();
        foreach ($sessions as $session) {
            $session->registrationsOpen = true;
        }
        $this->em->flush();

        return new SessionBulkResult(\count($sessions));
    }

    private function richText(?string $html): ?string
    {
        if (null === $html || '' === trim($html)) {
            return null;
        }
        $clean = trim($this->sanitizer->sanitize($html));

        return '' === $clean ? null : $clean;
    }

    private static function text(?string $value): ?string
    {
        return null === $value || '' === trim($value) ? null : trim($value);
    }
}

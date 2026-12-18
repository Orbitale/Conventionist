<?php

declare(strict_types=1);

namespace App\State\Registration;

use App\ApiResource\Registration\AttendeeForHost;
use App\ApiResource\Registration\MyRegistration;
use App\ApiResource\Registration\RegistrationBlockForManager;
use App\ApiResource\Registration\RegistrationByLink;
use App\ApiResource\Registration\RegistrationForManager;
use App\Domain\Event\EventLifecycle;
use App\Domain\Registration\RegistrationWindow;
use App\Domain\Schedule\Seats;
use App\Entity\Enum\RegistrationStatus;
use App\Entity\Enum\SignedLinkPurpose;
use App\Entity\Registration;
use App\Entity\RegistrationBlock;
use App\Entity\Session;
use App\State\Schedule\ScheduleReader;
use Symfony\Component\Clock\ClockInterface;

/**
 * Vues d'une inscription, une par audience (SEC-05, annexe B) : titulaire, porteur du lien (aucune
 * adresse), animateur (nom, effectif, présence), gestionnaire (coordonnées).
 */
final readonly class RegistrationView
{
    public function __construct(private RegistrationReader $registrations, private ScheduleReader $schedule, private ClockInterface $clock)
    {
    }

    /**
     * @param list<Registration> $registrations
     *
     * @return list<MyRegistration>
     */
    public function mine(array $registrations): array
    {
        $companions = $this->registrations->companions($registrations);

        return array_map(function (Registration $registration) use ($companions): MyRegistration {
            $session = $registration->session;
            $event = $session->event;

            return new MyRegistration(
                id: $registration->id,
                sessionId: $session->id,
                sessionTitle: $session->title,
                eventId: $event->id,
                eventName: $event->name,
                eventSlug: $event->slug,
                eventAvailable: EventLifecycle::isPublic($event->status),
                startsAt: self::local($session, $session->startsAt),
                endsAt: self::local($session, $session->endsAt),
                timezone: $event->timezone,
                locationFullName: $this->schedule->fullName($session->location),
                name: $registration->name,
                partySize: $registration->partySize,
                maxGroupSize: Seats::groupSize($session->maxGroupSize, $session->capacity),
                companions: $companions[$registration->id->toRfc4122()] ?? [],
                status: $registration->status,
                editable: $this->isEditable($registration),
                version: $registration->version,
                cancellationReason: $registration->cancellationReason,
                attendeeMessage: $session->attendeeMessage,
            );
        }, $registrations);
    }

    public function byLink(Registration $registration, SignedLinkPurpose $purpose): RegistrationByLink
    {
        $session = $registration->session;

        return new RegistrationByLink(
            purpose: $purpose,
            sessionId: $session->id,
            sessionTitle: $session->title,
            eventName: $session->event->name,
            eventSlug: $session->event->slug,
            startsAt: self::local($session, $session->startsAt),
            endsAt: self::local($session, $session->endsAt),
            timezone: $session->event->timezone,
            locationFullName: $this->schedule->fullName($session->location),
            name: $registration->name,
            partySize: $registration->partySize,
            companions: $this->registrations->companions([$registration])[$registration->id->toRfc4122()] ?? [],
            status: $registration->status,
            maxGroupSize: Seats::groupSize($session->maxGroupSize, $session->capacity),
            editable: $this->isEditable($registration),
            confirmBefore: null === $registration->confirmBefore ? null : self::local($session, $registration->confirmBefore),
            seatsLeft: Seats::left($session->capacity, $this->schedule->confirmedSeatsOf($session)),
        );
    }

    /**
     * @param list<Registration> $registrations
     *
     * @return list<AttendeeForHost>
     */
    public function forHost(array $registrations): array
    {
        return array_map(static fn (Registration $r): AttendeeForHost => new AttendeeForHost($r->id, $r->name, $r->partySize, $r->status, null !== $r->checkedInAt, $r->origin), $registrations);
    }

    /**
     * @param list<Registration> $registrations
     *
     * @return list<RegistrationForManager>
     */
    public function forManager(array $registrations): array
    {
        $companions = $this->registrations->companions($registrations);

        return array_map(fn (Registration $registration): RegistrationForManager => new RegistrationForManager(
            id: $registration->id,
            sessionId: $registration->session->id,
            sessionTitle: $registration->session->title,
            sessionStartsAt: self::local($registration->session, $registration->session->startsAt),
            name: $registration->name,
            partySize: $registration->partySize,
            companions: $companions[$registration->id->toRfc4122()] ?? [],
            status: $registration->status,
            origin: $registration->origin,
            attended: null !== $registration->checkedInAt,
            createdAt: $registration->createdAt,
            version: $registration->version,
            userId: true === $registration->user?->isDeleted() ? null : $registration->user?->getId(),
            email: $this->registrations->email($registration),
            manualContact: $registration->manualContact,
            cancellationReason: $registration->cancellationReason,
            confirmBefore: RegistrationStatus::Pending === $registration->status ? $registration->confirmBefore : null,
        ), $registrations);
    }

    public function block(RegistrationBlock $block): RegistrationBlockForManager
    {
        return new RegistrationBlockForManager(
            id: $block->id,
            createdAt: $block->createdAt,
            userId: $block->user?->getId(),
            email: $block->emailCanonical,
            displayName: $block->user?->getDisplayName(),
        );
    }

    private function isEditable(Registration $registration): bool
    {
        return $this->registrations->isActive($registration) && RegistrationWindow::isEditable($registration->session, $this->clock->now());
    }

    private static function local(Session $session, \DateTimeImmutable $instant): \DateTimeImmutable
    {
        return $instant->setTimezone(new \DateTimeZone($session->event->timezone));
    }
}

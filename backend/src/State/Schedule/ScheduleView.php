<?php

declare(strict_types=1);

namespace App\State\Schedule;

use App\ApiResource\Common\TimeRange;
use App\ApiResource\Schedule\LinkedShiftImpact;
use App\ApiResource\Schedule\OrganizationActivity;
use App\ApiResource\Schedule\PublicLocation;
use App\ApiResource\Schedule\PublicSession;
use App\ApiResource\Schedule\SessionChangeImpact;
use App\ApiResource\Schedule\SessionForHost;
use App\ApiResource\Schedule\SessionForManager;
use App\ApiResource\Schedule\SlotSession;
use App\ApiResource\Schedule\TimeSlotForManager;
use App\Domain\Event\EventLifecycle;
use App\Domain\Schedule\OverlapRule;
use App\Domain\Schedule\Seats;
use App\Entity\Activity;
use App\Entity\Enum\SessionAccess;
use App\Entity\Enum\SessionStatus;
use App\Entity\Event;
use App\Entity\Location;
use App\Entity\Session;
use App\Entity\TimeSlot;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Vues du programme, une par audience (SEC-05) : gestionnaire, animateur, public. Les instants
 * sont rendus avec le décalage du fuseau de l'évènement (PROG-R4, RT-01). Les vues publiques ne
 * portent ni places prises exactes hors jauge, ni message aux inscrits, ni identité autre que le
 * nom affiché des animateurs validés (annexe B).
 */
final readonly class ScheduleView
{
    public function __construct(
        private EntityManagerInterface $em,
        private ScheduleReader $reader,
        private LinkedShifts $linkedShifts,
        private ClockInterface $clock,
    ) {
    }

    private static function at(\DateTimeImmutable $instant, Event $event): \DateTimeImmutable
    {
        return $instant->setTimezone(new \DateTimeZone($event->timezone));
    }

    /**
     * @param list<TimeSlot> $slots créneaux d'un même évènement
     *
     * @return list<TimeSlotForManager>
     */
    public function slots(Event $event, array $slots): array
    {
        if ([] === $slots) {
            return [];
        }
        $sessions = $this->reader->plannedSessions($slots);
        $planned = array_values($sessions);
        $seats = $this->reader->seatsTaken($planned);
        $hosts = $this->reader->hostNames($planned);

        $from = min(array_map(static fn (TimeSlot $slot): \DateTimeImmutable => $slot->startsAt, $slots));
        $to = max(array_map(static fn (TimeSlot $slot): \DateTimeImmutable => $slot->endsAt, $slots));
        $others = array_map($this->reader->span(...), $this->reader->otherEventSlots($event, $from, $to));

        $views = [];
        foreach ($slots as $slot) {
            $span = $this->reader->span($slot);
            $overlaps = [];
            foreach ($others as $other) {
                // SEC-21 : la plage horaire seulement, jamais le nom ni l'identifiant de l'autre évènement.
                if (OverlapRule::overlaps($span, $other)) {
                    $overlaps[] = new TimeRange(self::at($other->startsAt, $event), self::at($other->endsAt, $event));
                }
            }
            $session = $sessions[$slot->id->toRfc4122()] ?? null;
            $views[] = new TimeSlotForManager(
                id: $slot->id,
                eventId: $event->id,
                locationId: $slot->location->id,
                startsAt: self::at($slot->startsAt, $event),
                endsAt: self::at($slot->endsAt, $event),
                exclusive: $slot->exclusive,
                proposable: $slot->proposable,
                otherEventOverlaps: $overlaps,
                version: $slot->version,
                equipment: $slot->equipment,
                session: null === $session ? null : new SlotSession(
                    id: $session->id,
                    title: $session->title,
                    activityType: $session->activityType,
                    visible: $session->visible,
                    access: $session->access,
                    registrationsOpen: $session->registrationsOpen,
                    seatsTaken: $seats[$session->id->toRfc4122()] ?? 0,
                    hosts: $hosts[$session->id->toRfc4122()] ?? [],
                    capacity: $session->capacity,
                ),
            );
        }

        return $views;
    }

    public function slot(TimeSlot $slot): TimeSlotForManager
    {
        return $this->slots($slot->event, [$slot])[0];
    }

    /**
     * @param list<Session> $sessions
     *
     * @return list<SessionForManager>
     */
    public function sessionsForManager(array $sessions): array
    {
        $seats = $this->reader->seatsTaken($sessions);
        $counts = $this->reader->registrationCounts($sessions);
        $hosts = $this->reader->hostNames($sessions);

        return array_map(fn (Session $session): SessionForManager => new SessionForManager(
            id: $session->id,
            eventId: $session->event->id,
            activityId: $session->activity->id,
            title: $session->title,
            activityType: $session->activityType,
            hosts: $hosts[$session->id->toRfc4122()] ?? [],
            startsAt: self::at($session->startsAt, $session->event),
            endsAt: self::at($session->endsAt, $session->event),
            locationId: $session->location->id,
            locationFullName: $this->reader->fullName($session->location),
            access: $session->access,
            registrationsOpen: $session->registrationsOpen,
            maxGroupSize: $session->maxGroupSize,
            visible: $session->visible,
            status: $session->status,
            seatsTaken: $seats[$session->id->toRfc4122()] ?? 0,
            registrationCount: $counts[$session->id->toRfc4122()] ?? 0,
            version: $session->version,
            timeSlotId: $session->timeSlot?->id,
            proposalId: $session->proposal?->id,
            description: $session->description,
            audience: $session->audience,
            capacity: $session->capacity,
            attendeeMessage: $session->attendeeMessage,
            cancellationReason: SessionStatus::Cancelled === $session->status ? $session->cancellationReason : null,
        ), $sessions);
    }

    public function sessionForManager(Session $session): SessionForManager
    {
        return $this->sessionsForManager([$session])[0];
    }

    public function sessionForHost(Session $session): SessionForHost
    {
        return $this->sessionsForHost([$session])[0];
    }

    /**
     * Page « Ma séance » (PROP-09) : places prises / jauge et nombre de bénévoles, jamais
     * d'identité d'inscrit ou de bénévole.
     *
     * @param list<Session> $sessions
     *
     * @return list<SessionForHost>
     */
    public function sessionsForHost(array $sessions): array
    {
        $seats = $this->reader->seatsTaken($sessions);
        $volunteers = $this->linkedShifts->volunteerCounts($sessions);

        return array_map(fn (Session $session): SessionForHost => new SessionForHost(
            id: $session->id,
            eventId: $session->event->id,
            eventName: $session->event->name,
            eventSlug: $session->event->slug,
            eventAvailable: EventLifecycle::isPublic($session->event->status),
            title: $session->title,
            startsAt: self::at($session->startsAt, $session->event),
            endsAt: self::at($session->endsAt, $session->event),
            timezone: $session->event->timezone,
            locationId: $session->location->id,
            locationFullName: $this->reader->fullName($session->location),
            access: $session->access,
            registrationsOpen: $session->registrationsOpen,
            seatsTaken: $seats[$session->id->toRfc4122()] ?? 0,
            status: $session->status,
            canManageAttendees: $session->event->hostsManageRegistrations,
            volunteerCount: $volunteers[$session->id->toRfc4122()] ?? 0,
            version: $session->version,
            slotEquipment: $session->timeSlot?->equipment,
            requiredEquipment: $session->activity->requiredEquipment,
            capacity: $session->capacity,
            cancellationReason: SessionStatus::Cancelled === $session->status ? $session->cancellationReason : null,
        ), $sessions);
    }

    /**
     * @param list<Session> $sessions séances d'un même évènement publié au programme publié
     *
     * @return list<PublicSession>
     */
    public function publicSessions(array $sessions): array
    {
        $seats = $this->reader->confirmedSeats($sessions);
        $hosts = $this->reader->hostNames($sessions);
        $now = $this->clock->now();

        return array_map(function (Session $session) use ($seats, $hosts, $now): PublicSession {
            $event = $session->event;
            $taken = $seats[$session->id->toRfc4122()] ?? 0;
            $planned = SessionStatus::Planned === $session->status;
            $bookable = $planned && SessionAccess::Registration === $session->access;

            return new PublicSession(
                id: $session->id,
                eventSlug: $event->slug,
                title: $session->title,
                activityType: $session->activityType,
                hosts: $hosts[$session->id->toRfc4122()] ?? [],
                startsAt: self::at($session->startsAt, $event),
                endsAt: self::at($session->endsAt, $event),
                locationId: $session->location->id,
                locationFullName: $this->reader->fullName($session->location),
                locationType: $session->location->type,
                access: $session->access,
                // Ouverture effective (INS-01) : réglages de la séance et de l'évènement, séance non commencée.
                registrationsOpen: $bookable && $session->registrationsOpen
                    && !Seats::hasStarted($session->startsAt, $now)
                    && EventLifecycle::isOpenFrom($event->registrationsOpen, $event->registrationsOpenAt, $event->endsAt, $now),
                full: $bookable && Seats::isFull($session->capacity, $taken),
                maxGroupSize: $session->maxGroupSize,
                status: $session->status,
                description: $session->description,
                audience: $session->audience,
                capacity: $session->capacity,
                seatsLeft: Seats::left($session->capacity, $taken),
                cancellationReason: $planned ? null : $session->cancellationReason,
            );
        }, $sessions);
    }

    public function publicLocation(Location $location): PublicLocation
    {
        return new PublicLocation(
            id: $location->id,
            type: $location->type,
            name: $location->name,
            fullName: $this->reader->fullName($location),
            position: $location->position,
            parentId: $location->parent?->id,
            accessibilityNotes: $location->accessibilityNotes,
        );
    }

    public function activity(Activity $activity): OrganizationActivity
    {
        $event = $activity->organizerEvent ?? throw new \LogicException('Activité sans évènement organisateur.');

        return new OrganizationActivity(
            id: $activity->id,
            eventId: $event->id,
            name: $activity->name,
            type: $activity->type,
            sessionCount: (int) $this->em->createQuery(\sprintf('SELECT COUNT(s.id) FROM %s s WHERE s.activity = :activity', Session::class))->setParameter('activity', $activity)->getSingleScalarResult(),
            version: $activity->version,
            description: $activity->description,
            audience: $activity->audience,
            hostDisplayName: $activity->hostDisplayName,
        );
    }

    /**
     * Ce qu'un déplacement, une modification d'horaire ou une annulation touche (PROG-04, PROG-08,
     * PROG-09) : des compteurs et les créneaux bénévoles liés, aucun nom.
     */
    public function impact(Session $session): SessionChangeImpact
    {
        $event = $session->event;

        return new SessionChangeImpact(
            registrationCount: $this->reader->registrationCounts([$session])[$session->id->toRfc4122()] ?? 0,
            attendeeCount: $this->reader->seatsTakenOf($session),
            linkedShifts: array_map(static fn (array $row): LinkedShiftImpact => new LinkedShiftImpact(
                shiftId: $row['shift']->id,
                postName: $row['shift']->post->name,
                startsAt: self::at($row['shift']->startsAt, $event),
                endsAt: self::at($row['shift']->endsAt, $event),
                assignedCount: $row['assigned'],
            ), $this->linkedShifts->of($session)),
        );
    }
}

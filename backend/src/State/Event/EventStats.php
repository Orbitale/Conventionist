<?php

declare(strict_types=1);

namespace App\State\Event;

use App\ApiResource\Event\AlertSubject;
use App\ApiResource\Event\EventAlert;
use App\ApiResource\Event\EventDashboard;
use App\Domain\Event\HostOverlapRule;
use App\Domain\Event\ShiftStaffing;
use App\Entity\ActivityUpdateRequest;
use App\Entity\Enum\AssignmentStatus;
use App\Entity\Enum\ProposalStatus;
use App\Entity\Enum\RegistrationStatus;
use App\Entity\Enum\RequestStatus;
use App\Entity\Enum\SessionStatus;
use App\Entity\Enum\VolunteerStatus;
use App\Entity\Event;
use App\Entity\Proposal;
use App\Entity\Registration;
use App\Entity\Session;
use App\Entity\SessionCancellationRequest;
use App\Entity\SessionHost;
use App\Entity\ShiftAssignment;
use App\Entity\TimeSlot;
use App\Entity\User;
use App\Entity\Volunteer;
use App\Entity\VolunteerRequest;
use App\Entity\VolunteerShift;
use App\State\Schedule\ScheduleReader;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Compteurs et alertes d'un évènement (EVT-01, EVT-03, EVT-10), calculés à la lecture : aucune
 * identité, sauf le nom affiché d'un animateur dans l'alerte `host_overlap` (audience
 * gestionnaire, annexe B).
 */
final readonly class EventStats
{
    public const string SHIFT_UNDERSTAFFED = 'shift_understaffed';
    public const string HOST_OVERLAP = 'host_overlap';

    public function __construct(
        private EntityManagerInterface $em,
        private ScheduleReader $schedule,
        private ClockInterface $clock,
    ) {
    }

    public function pendingProposals(Event $event, ProposalStatus $status = ProposalStatus::Submitted): int
    {
        return self::of($event, $this->countProposals([$event], $status));
    }

    public function pendingVolunteers(Event $event): int
    {
        return self::of($event, $this->countPendingVolunteers([$event]));
    }

    /** Inscriptions actives (confirmées ou à confirmer) de l'évènement. */
    public function activeRegistrations(Event $event): int
    {
        return $this->count(\sprintf('SELECT COUNT(r.id) FROM %s r JOIN r.session s WHERE s.event = :event AND r.status IN (:active)', Registration::class), $event, ['active' => [RegistrationStatus::Pending, RegistrationStatus::Confirmed]]);
    }

    /** Candidatures en cours (à confirmer, en attente, acceptées) de l'évènement. */
    public function activeVolunteers(Event $event): int
    {
        return $this->count(\sprintf('SELECT COUNT(v.id) FROM %s v WHERE v.event = :event AND v.status IN (:active)', Volunteer::class), $event, ['active' => [VolunteerStatus::PendingConfirmation, VolunteerStatus::Pending, VolunteerStatus::Accepted]]);
    }

    public function openCancellationRequests(Event $event): int
    {
        return self::of($event, $this->countOpenSessionRequests([$event], SessionCancellationRequest::class));
    }

    public function openVolunteerRequests(Event $event): int
    {
        return self::of($event, $this->countOpenSessionRequests([$event], VolunteerRequest::class));
    }

    public function pendingActivityUpdates(Event $event): int
    {
        return self::of($event, $this->countOpenActivityUpdates([$event]));
    }

    /**
     * Ce qui attend une action, pour toute une page d'évènements (EVT-01) : une requête par
     * compteur, quel que soit le nombre d'évènements.
     *
     * @param list<Event> $events
     *
     * @return array<string, array{pendingProposals: int, pendingVolunteers: int, understaffedShifts: int, openRequests: int}> par identifiant d'évènement
     */
    public function pending(array $events): array
    {
        if ([] === $events) {
            return [];
        }
        $proposals = $this->countProposals($events, ProposalStatus::Submitted);
        $volunteers = $this->countPendingVolunteers($events);
        $requests = [
            $this->countOpenSessionRequests($events, SessionCancellationRequest::class),
            $this->countOpenSessionRequests($events, VolunteerRequest::class),
            $this->countOpenActivityUpdates($events),
        ];
        $understaffed = [];
        foreach ($this->understaffedAmong($events) as $row) {
            $id = $row['shift']->event->id->toRfc4122();
            $understaffed[$id] = ($understaffed[$id] ?? 0) + 1;
        }

        $pending = [];
        foreach ($events as $event) {
            $pending[$event->id->toRfc4122()] = [
                'pendingProposals' => self::of($event, $proposals),
                'pendingVolunteers' => self::of($event, $volunteers),
                'understaffedShifts' => self::of($event, $understaffed),
                'openRequests' => array_sum(array_map(static fn (array $counts): int => self::of($event, $counts), $requests)),
            ];
        }

        return $pending;
    }

    /**
     * Créneaux bénévoles non terminés en manque (BENO-04), chronologiques.
     *
     * @return list<array{shift: VolunteerShift, minimum: int, assigned: int, startsAt: \DateTimeImmutable, endsAt: \DateTimeImmutable}>
     */
    public function understaffedShifts(Event $event): array
    {
        return $this->understaffedAmong([$event]);
    }

    /**
     * @param list<Event> $events
     *
     * @return list<array{shift: VolunteerShift, minimum: int, assigned: int, startsAt: \DateTimeImmutable, endsAt: \DateTimeImmutable}>
     */
    private function understaffedAmong(array $events): array
    {
        /** @var list<VolunteerShift> $shifts */
        $shifts = $this->em->createQueryBuilder()
            ->select('s', 'p')->from(VolunteerShift::class, 's')->join('s.post', 'p')
            ->where('s.event IN (:events) AND s.endsAt > :now AND s.minVolunteers > 0')
            ->setParameter('events', $events)->setParameter('now', $this->clock->now(), Types::DATETIMETZ_IMMUTABLE)
            ->orderBy('s.startsAt', 'ASC')->addOrderBy('s.id', 'ASC')
            ->getQuery()->getResult();
        if ([] === $shifts) {
            return [];
        }
        /** @var list<array{shift: string, total: int|string}> $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('IDENTITY(a.shift) AS shift', 'COUNT(a.id) AS total')->from(ShiftAssignment::class, 'a')
            ->where('a.shift IN (:shifts) AND a.status IN (:active)')
            ->setParameter('shifts', $shifts)
            ->setParameter('active', [AssignmentStatus::Assigned, AssignmentStatus::Present, AssignmentStatus::Done])
            ->groupBy('a.shift')->getQuery()->getArrayResult();
        $assigned = [];
        foreach ($rows as $row) {
            $assigned[$row['shift']] = (int) $row['total'];
        }

        $understaffed = [];
        foreach ($shifts as $shift) {
            $count = $assigned[$shift->id->toRfc4122()] ?? 0;
            if (ShiftStaffing::missing($shift->minVolunteers, $count) > 0) {
                $understaffed[] = ['shift' => $shift, 'minimum' => $shift->minVolunteers, 'assigned' => $count, 'startsAt' => $shift->startsAt, 'endsAt' => $shift->endsAt];
            }
        }

        return $understaffed;
    }

    /**
     * EVT-10 : liste complète, dans un ordre stable (manques par début de créneau, puis
     * recoupements d'animateurs par début de séance).
     *
     * @return list<EventAlert>
     */
    public function alerts(Event $event): array
    {
        $alerts = [];
        foreach ($this->understaffedShifts($event) as $row) {
            $alerts[] = new EventAlert(self::SHIFT_UNDERSTAFFED, [new AlertSubject('shift', $row['shift']->id, $row['shift']->post->name)]);
        }

        /** @var list<Session> $sessions */
        $sessions = $this->em->createQueryBuilder()
            ->select('s')->from(Session::class, 's')
            ->where('s.event = :event AND s.status = :planned')
            ->setParameter('event', $event)->setParameter('planned', SessionStatus::Planned)
            ->getQuery()->getResult();
        if ([] === $sessions) {
            return $alerts;
        }
        /** @var list<SessionHost> $hosts */
        $hosts = $this->em->createQueryBuilder()
            ->select('h', 'u')->from(SessionHost::class, 'h')->join('h.user', 'u')
            ->where('h.session IN (:sessions)')->setParameter('sessions', $sessions)
            ->getQuery()->getResult();
        $hostIds = [];
        $users = [];
        foreach ($hosts as $host) {
            if ($host->user instanceof User) {
                $hostIds[$host->session->id->toRfc4122()][] = $host->user->getId()->toRfc4122();
                $users[$host->user->getId()->toRfc4122()] = $host;
            }
        }
        $byId = [];
        $input = [];
        foreach ($sessions as $session) {
            $id = $session->id->toRfc4122();
            $byId[$id] = $session;
            $input[] = ['id' => $id, 'startsAt' => $session->startsAt, 'endsAt' => $session->endsAt, 'hosts' => $hostIds[$id] ?? []];
        }
        foreach (HostOverlapRule::detect($input) as $overlap) {
            $alerts[] = new EventAlert(self::HOST_OVERLAP, [
                new AlertSubject('user', Uuid::fromString($overlap['host']), $users[$overlap['host']]->displayName),
                new AlertSubject('session', $byId[$overlap['first']]->id, $byId[$overlap['first']]->title),
                new AlertSubject('session', $byId[$overlap['second']]->id, $byId[$overlap['second']]->title),
            ]);
        }

        return $alerts;
    }

    public function dashboard(Event $event): EventDashboard
    {
        $slots = $this->count(\sprintf('SELECT COUNT(t.id) FROM %s t WHERE t.event = :event', TimeSlot::class), $event);
        /** @var list<Session> $sessions */
        $sessions = $this->em->createQueryBuilder()
            ->select('s')->from(Session::class, 's')
            ->where('s.event = :event AND s.status = :planned')
            ->setParameter('event', $event)->setParameter('planned', SessionStatus::Planned)
            ->getQuery()->getResult();
        $capacity = 0;
        $unlimited = 0;
        foreach ($sessions as $session) {
            if (null === $session->capacity) {
                ++$unlimited;
            } else {
                $capacity += $session->capacity;
            }
        }
        $understaffed = $this->understaffedShifts($event);

        return new EventDashboard(
            status: $event->status,
            schedulePublished: $event->schedulePublished,
            emptySlots: max(0, $slots - \count($sessions)),
            filledSlots: \count($sessions),
            pendingProposals: $this->pendingProposals($event),
            shortlistedProposals: $this->pendingProposals($event, ProposalStatus::Shortlisted),
            seatsTaken: array_sum($this->schedule->seatsTaken($sessions)),
            totalCapacity: $capacity,
            unlimitedSessions: $unlimited,
            understaffedShifts: \count($understaffed),
            hoursToFill: ShiftStaffing::hoursToFill($understaffed),
            pendingVolunteers: $this->pendingVolunteers($event),
            openCancellationRequests: $this->openCancellationRequests($event),
            openVolunteerRequests: $this->openVolunteerRequests($event),
            pendingActivityUpdates: $this->pendingActivityUpdates($event),
            alertCount: \count($this->alerts($event)),
        );
    }

    /**
     * @param list<Event> $events
     *
     * @return array<string, int>
     */
    private function countProposals(array $events, ProposalStatus $status): array
    {
        return $this->countByEvent(\sprintf('SELECT IDENTITY(p.event) AS event, COUNT(p.id) AS total FROM %s p WHERE p.event IN (:events) AND p.status = :status GROUP BY p.event', Proposal::class), $events, ['status' => $status]);
    }

    /**
     * @param list<Event> $events
     *
     * @return array<string, int>
     */
    private function countPendingVolunteers(array $events): array
    {
        return $this->countByEvent(\sprintf('SELECT IDENTITY(v.event) AS event, COUNT(v.id) AS total FROM %s v WHERE v.event IN (:events) AND v.status = :status GROUP BY v.event', Volunteer::class), $events, ['status' => VolunteerStatus::Pending]);
    }

    /**
     * @param list<Event>                                                             $events
     * @param class-string<SessionCancellationRequest>|class-string<VolunteerRequest> $class
     *
     * @return array<string, int>
     */
    private function countOpenSessionRequests(array $events, string $class): array
    {
        return $this->countByEvent(\sprintf('SELECT IDENTITY(s.event) AS event, COUNT(r.id) AS total FROM %s r JOIN r.session s WHERE s.event IN (:events) AND r.status = :open GROUP BY s.event', $class), $events, ['open' => RequestStatus::Open]);
    }

    /**
     * @param list<Event> $events
     *
     * @return array<string, int>
     */
    private function countOpenActivityUpdates(array $events): array
    {
        return $this->countByEvent(\sprintf('SELECT IDENTITY(r.event) AS event, COUNT(r.id) AS total FROM %s r WHERE r.event IN (:events) AND r.status = :open GROUP BY r.event', ActivityUpdateRequest::class), $events, ['open' => RequestStatus::Open]);
    }

    /**
     * @param array<string, int> $counts
     */
    private static function of(Event $event, array $counts): int
    {
        return $counts[$event->id->toRfc4122()] ?? 0;
    }

    /**
     * @param list<Event>          $events
     * @param array<string, mixed> $parameters
     *
     * @return array<string, int>
     */
    private function countByEvent(string $dql, array $events, array $parameters): array
    {
        /** @var list<array{event: string, total: int|string}> $rows */
        $rows = $this->em->createQuery($dql)->setParameters(['events' => $events] + $parameters)->getArrayResult();
        $counts = [];
        foreach ($rows as $row) {
            $counts[$row['event']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function count(string $dql, Event $event, array $parameters = []): int
    {
        return (int) $this->em->createQuery($dql)->setParameters(['event' => $event] + $parameters)->getSingleScalarResult();
    }
}

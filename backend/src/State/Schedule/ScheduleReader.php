<?php

declare(strict_types=1);

namespace App\State\Schedule;

use App\Domain\Schedule\SlotSpan;
use App\Entity\Enum\EventStatus;
use App\Entity\Enum\RegistrationStatus;
use App\Entity\Enum\SessionStatus;
use App\Entity\Event;
use App\Entity\Location;
use App\Entity\Registration;
use App\Entity\Session;
use App\Entity\SessionHost;
use App\Entity\TimeSlot;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Lectures communes du programme : lignée et nom complet d'un emplacement, créneaux d'une période,
 * séance d'un créneau, places prises (INS-02), animateurs affichés. Service partagé avec C3b et C4.
 */
final readonly class ScheduleReader
{
    public const string SEPARATOR = ' › ';

    public function __construct(private EntityManagerInterface $em, private ClockInterface $clock)
    {
    }

    /**
     * Identifiants de l'étage jusqu'à l'emplacement, inclus.
     *
     * @return non-empty-list<string>
     */
    public function path(Location $location): array
    {
        $path = [$location->id->toRfc4122()];
        for ($parent = $location->parent, $depth = 0; null !== $parent && $depth < 8; $parent = $parent->parent, ++$depth) {
            array_unshift($path, $parent->id->toRfc4122());
        }

        return $path;
    }

    /**
     * « Étage › Salle › Stand ».
     */
    public function fullName(Location $location): string
    {
        $names = [$location->name];
        for ($parent = $location->parent, $depth = 0; null !== $parent && $depth < 8; $parent = $parent->parent, ++$depth) {
            array_unshift($names, $parent->name);
        }

        return implode(self::SEPARATOR, $names);
    }

    public function span(TimeSlot $slot): SlotSpan
    {
        return new SlotSpan($slot->id->toRfc4122(), $this->path($slot->location), $slot->startsAt, $slot->endsAt, $slot->exclusive);
    }

    /**
     * Créneaux d'un évènement recoupant [from, to[ (tous si les bornes manquent), chronologiques.
     *
     * @return list<TimeSlot>
     */
    public function slots(Event $event, ?\DateTimeImmutable $from = null, ?\DateTimeImmutable $to = null): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('t', 'l')->from(TimeSlot::class, 't')->join('t.location', 'l')
            ->where('t.event = :event')->setParameter('event', $event)
            ->orderBy('t.startsAt', 'ASC')->addOrderBy('t.id', 'ASC');
        if (null !== $from && null !== $to) {
            $qb->andWhere('t.startsAt < :to AND t.endsAt > :from')->setParameter('from', $from, Types::DATETIMETZ_IMMUTABLE)->setParameter('to', $to, Types::DATETIMETZ_IMMUTABLE);
        }
        /** @var list<TimeSlot> $slots */
        $slots = $qb->getQuery()->getResult();

        return $slots;
    }

    /**
     * Créneaux des **autres** évènements non archivés du même lieu qui recoupent la période
     * (PROG-R2 : simple avertissement, SEC-21).
     *
     * @return list<TimeSlot>
     */
    public function otherEventSlots(Event $event, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        /** @var list<TimeSlot> $slots */
        $slots = $this->em->createQueryBuilder()
            ->select('t', 'l')->from(TimeSlot::class, 't')->join('t.location', 'l')->join('t.event', 'e')
            ->where('e.venue = :venue AND e <> :event AND e.status <> :archived')
            ->andWhere('t.startsAt < :to AND t.endsAt > :from')
            ->setParameter('venue', $event->venue)->setParameter('event', $event)->setParameter('archived', EventStatus::Archived)
            ->setParameter('from', $from, Types::DATETIMETZ_IMMUTABLE)->setParameter('to', $to, Types::DATETIMETZ_IMMUTABLE)
            ->orderBy('t.startsAt', 'ASC')
            ->getQuery()->getResult();

        return $slots;
    }

    public function plannedSession(TimeSlot $slot): ?Session
    {
        return $this->em->getRepository(Session::class)->findOneBy(['timeSlot' => $slot, 'status' => SessionStatus::Planned]);
    }

    /**
     * @param list<TimeSlot> $slots
     *
     * @return array<string, Session> identifiant du créneau => séance planifiée
     */
    public function plannedSessions(array $slots): array
    {
        if ([] === $slots) {
            return [];
        }
        /** @var list<Session> $sessions */
        $sessions = $this->em->createQueryBuilder()
            ->select('s')->from(Session::class, 's')
            ->where('s.timeSlot IN (:slots) AND s.status = :planned')
            ->setParameter('slots', $slots)->setParameter('planned', SessionStatus::Planned)
            ->getQuery()->getResult();
        $bySlot = [];
        foreach ($sessions as $session) {
            if (null !== $session->timeSlot) {
                $bySlot[$session->timeSlot->id->toRfc4122()] = $session;
            }
        }

        return $bySlot;
    }

    /**
     * Places prises (INS-02) : effectifs des inscriptions confirmées, et à confirmer dont
     * l'échéance n'est pas passée. Calculé à la lecture.
     *
     * @param list<Session> $sessions
     *
     * @return array<string, int> identifiant de séance => places prises (0 si aucune)
     */
    public function seatsTaken(array $sessions): array
    {
        return $this->registrationSums($sessions, 'COALESCE(SUM(r.partySize), 0)');
    }

    /**
     * Places **confirmées** : seule jauge montrée au public. Une demande à confirmer n'existe que si
     * l'adresse saisie n'était ni inscrite ni bloquée ; la compter ici le révélerait (INS-04). Le
     * contrôle des places, lui, passe toujours par `seatsTaken()`.
     *
     * @param list<Session> $sessions
     *
     * @return array<string, int>
     */
    public function confirmedSeats(array $sessions): array
    {
        return $this->registrationSums($sessions, 'COALESCE(SUM(r.partySize), 0)', true);
    }

    public function confirmedSeatsOf(Session $session): int
    {
        return $this->confirmedSeats([$session])[$session->id->toRfc4122()];
    }

    public function seatsTakenOf(Session $session): int
    {
        return $this->seatsTaken([$session])[$session->id->toRfc4122()];
    }

    /**
     * Nombre d'inscriptions actives (mêmes critères que les places prises).
     *
     * @param list<Session> $sessions
     *
     * @return array<string, int>
     */
    public function registrationCounts(array $sessions): array
    {
        return $this->registrationSums($sessions, 'COUNT(r.id)');
    }

    /**
     * Noms affichés des animateurs validés (copie figée, PROG-R6), dans l'ordre.
     *
     * @param list<Session> $sessions
     *
     * @return array<string, list<string>>
     */
    public function hostNames(array $sessions): array
    {
        $names = [];
        foreach ($sessions as $session) {
            $names[$session->id->toRfc4122()] = [];
        }
        if ([] === $sessions) {
            return [];
        }
        /** @var list<SessionHost> $hosts */
        $hosts = $this->em->createQueryBuilder()
            ->select('h')->from(SessionHost::class, 'h')
            ->where('h.session IN (:sessions)')->setParameter('sessions', $sessions)
            ->orderBy('h.position', 'ASC')->addOrderBy('h.id', 'ASC')
            ->getQuery()->getResult();
        foreach ($hosts as $host) {
            $names[$host->session->id->toRfc4122()][] = $host->displayName;
        }

        return $names;
    }

    /**
     * @param list<Session> $sessions
     *
     * @return array<string, int>
     */
    private function registrationSums(array $sessions, string $expression, bool $confirmedOnly = false): array
    {
        $sums = [];
        foreach ($sessions as $session) {
            $sums[$session->id->toRfc4122()] = 0;
        }
        if ([] === $sessions) {
            return [];
        }
        $qb = $this->em->createQueryBuilder()
            ->select('IDENTITY(r.session) AS session', $expression.' AS total')->from(Registration::class, 'r')
            ->where('r.session IN (:sessions)')
            ->setParameter('sessions', $sessions)->setParameter('confirmed', RegistrationStatus::Confirmed)
            ->groupBy('r.session');
        if ($confirmedOnly) {
            $qb->andWhere('r.status = :confirmed');
        } else {
            $qb->andWhere('r.status = :confirmed OR (r.status = :pending AND (r.confirmBefore IS NULL OR r.confirmBefore > :now))')
                ->setParameter('pending', RegistrationStatus::Pending)->setParameter('now', $this->clock->now(), Types::DATETIMETZ_IMMUTABLE);
        }
        /** @var list<array{session: string, total: int|string}> $rows */
        $rows = $qb->getQuery()->getArrayResult();
        foreach ($rows as $row) {
            $sums[$row['session']] = (int) $row['total'];
        }

        return $sums;
    }
}

<?php

declare(strict_types=1);

namespace App\State\Volunteer;

use App\Domain\Volunteer\AssignmentTransitions;
use App\Entity\Enum\VolunteerStatus;
use App\Entity\Event;
use App\Entity\ShiftAssignment;
use App\Entity\ShiftWish;
use App\Entity\TeamLead;
use App\Entity\Volunteer;
use App\Entity\VolunteerAvailability;
use App\Entity\VolunteerPost;
use App\Entity\VolunteerShift;
use App\Entity\VolunteerTeam;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Lectures du bénévolat, toujours chargées en lot (pas une requête par ligne).
 */
final readonly class VolunteerReader
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /**
     * Affectations actives par créneau.
     *
     * @param list<VolunteerShift> $shifts
     *
     * @return array<string, int>
     */
    public function filled(array $shifts): array
    {
        if ([] === $shifts) {
            return [];
        }
        /** @var list<array{shift: string, total: int|string}> $rows */
        $rows = $this->em->createQuery(\sprintf('SELECT IDENTITY(a.shift) AS shift, COUNT(a.id) AS total FROM %s a WHERE a.shift IN (:shifts) AND a.status IN (:active) GROUP BY a.shift', ShiftAssignment::class))
            ->setParameters(['shifts' => $shifts, 'active' => AssignmentTransitions::ACTIVE])->getArrayResult();
        $counts = [];
        foreach ($rows as $row) {
            $counts[$row['shift']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * Postes d'un évènement, dans l'ordre d'affichage (équipe, rang).
     *
     * @param list<VolunteerTeam>|null $teams nul = tous
     *
     * @return list<VolunteerPost>
     */
    public function posts(Event $event, ?array $teams = null, bool $publicOnly = false): array
    {
        $qb = $this->em->createQueryBuilder()->select('p', 't', 'l')->from(VolunteerPost::class, 'p')->leftJoin('p.team', 't')->leftJoin('p.location', 'l')
            ->where('p.event = :event')->setParameter('event', $event)
            ->orderBy('t.position', 'ASC')->addOrderBy('t.id', 'ASC')->addOrderBy('p.position', 'ASC')->addOrderBy('p.id', 'ASC');
        if (null !== $teams) {
            $qb->andWhere('p.team IN (:teams)')->setParameter('teams', $teams);
        }
        if ($publicOnly) {
            $qb->andWhere('p.public = true');
        }
        /** @var list<VolunteerPost> $posts */
        $posts = $qb->getQuery()->getResult();

        return $posts;
    }

    /**
     * Créneaux de ces postes, chronologiques.
     *
     * @param list<VolunteerPost> $posts
     *
     * @return list<VolunteerShift>
     */
    public function shiftsOf(array $posts): array
    {
        if ([] === $posts) {
            return [];
        }
        /** @var list<VolunteerShift> $shifts */
        $shifts = $this->em->createQuery(\sprintf('SELECT s, p, x FROM %s s JOIN s.post p LEFT JOIN s.session x WHERE s.post IN (:posts) ORDER BY s.startsAt ASC, s.id ASC', VolunteerShift::class))
            ->setParameter('posts', $posts)->getResult();

        return $shifts;
    }

    /**
     * @param list<VolunteerPost> $posts
     *
     * @return array<string, int> nombre de créneaux par poste
     */
    public function shiftCounts(array $posts): array
    {
        return $this->counts('SELECT IDENTITY(o.post) AS id, COUNT(o.id) AS total FROM %s o WHERE o.post IN (:owners) GROUP BY o.post', VolunteerShift::class, $posts);
    }

    /**
     * @param list<VolunteerTeam> $teams
     *
     * @return array<string, int> nombre de postes par équipe
     */
    public function postCounts(array $teams): array
    {
        return $this->counts('SELECT IDENTITY(o.team) AS id, COUNT(o.id) AS total FROM %s o WHERE o.team IN (:owners) GROUP BY o.team', VolunteerPost::class, $teams);
    }

    /**
     * @param list<VolunteerTeam> $teams
     *
     * @return array<string, list<TeamLead>> responsables par équipe, du plus ancien au plus récent
     */
    public function leads(array $teams): array
    {
        if ([] === $teams) {
            return [];
        }
        /** @var list<TeamLead> $rows */
        $rows = $this->em->createQuery(\sprintf('SELECT l, u FROM %s l JOIN l.user u WHERE l.team IN (:teams) ORDER BY l.addedAt ASC, l.id ASC', TeamLead::class))
            ->setParameter('teams', $teams)->getResult();
        $byTeam = [];
        foreach ($rows as $row) {
            $byTeam[$row->team->id->toRfc4122()][] = $row;
        }

        return $byTeam;
    }

    /**
     * @param list<Volunteer> $volunteers
     *
     * @return array<string, list<VolunteerAvailability>> par fiche, chronologiques
     */
    public function availabilities(array $volunteers): array
    {
        /** @var list<VolunteerAvailability> $rows */
        $rows = [] === $volunteers ? [] : $this->em->createQuery(\sprintf('SELECT a FROM %s a WHERE a.volunteer IN (:volunteers) ORDER BY a.startsAt ASC, a.id ASC', VolunteerAvailability::class))
            ->setParameter('volunteers', $volunteers)->getResult();

        return self::byVolunteer($rows);
    }

    /**
     * Souhaits par fiche, chronologiques.
     *
     * @param list<Volunteer>          $volunteers
     * @param list<VolunteerTeam>|null $teams      nul = tous ; sinon sur les postes de ces équipes
     *
     * @return array<string, list<ShiftWish>>
     */
    public function wishes(array $volunteers, ?array $teams = null): array
    {
        if ([] === $volunteers || [] === $teams) {
            return [];
        }
        $qb = $this->em->createQueryBuilder()->select('w', 'p')->from(ShiftWish::class, 'w')->join('w.post', 'p')
            ->where('w.volunteer IN (:volunteers)')->setParameter('volunteers', $volunteers)
            ->orderBy('w.startsAt', 'ASC')->addOrderBy('w.id', 'ASC');
        if (null !== $teams) {
            $qb->andWhere('p.team IN (:teams)')->setParameter('teams', $teams);
        }
        /** @var list<ShiftWish> $rows */
        $rows = $qb->getQuery()->getResult();

        return self::byVolunteer($rows);
    }

    /**
     * Affectations par fiche, chronologiques, quel que soit leur état.
     *
     * @param list<Volunteer> $volunteers
     *
     * @return array<string, list<ShiftAssignment>>
     */
    public function assignments(array $volunteers): array
    {
        /** @var list<ShiftAssignment> $rows */
        $rows = [] === $volunteers ? [] : $this->em->createQuery(\sprintf('SELECT a, s, p, l FROM %s a JOIN a.shift s JOIN s.post p LEFT JOIN p.location l WHERE a.volunteer IN (:volunteers) ORDER BY s.startsAt ASC, a.id ASC', ShiftAssignment::class))
            ->setParameter('volunteers', $volunteers)->getResult();

        return self::byVolunteer($rows);
    }

    /**
     * Affectations actives d'un créneau.
     *
     * @return list<ShiftAssignment>
     */
    public function activeAssignments(VolunteerShift $shift): array
    {
        /** @var list<ShiftAssignment> $rows */
        $rows = $this->em->createQuery(\sprintf('SELECT a, v FROM %s a JOIN a.volunteer v WHERE a.shift = :shift AND a.status IN (:active) ORDER BY a.id ASC', ShiftAssignment::class))
            ->setParameters(['shift' => $shift, 'active' => AssignmentTransitions::ACTIVE])->getResult();

        return $rows;
    }

    /**
     * Fiches acceptées d'un évènement, par nom.
     *
     * @return list<Volunteer>
     */
    public function accepted(Event $event): array
    {
        /** @var list<Volunteer> $rows */
        $rows = $this->em->createQuery(\sprintf('SELECT v FROM %s v WHERE v.event = :event AND v.status = :accepted ORDER BY v.name ASC, v.id ASC', Volunteer::class))
            ->setParameters(['event' => $event, 'accepted' => VolunteerStatus::Accepted])->getResult();

        return $rows;
    }

    /**
     * @param list<VolunteerPost>|list<VolunteerTeam> $owners
     *
     * @return array<string, int>
     */
    private function counts(string $dql, string $class, array $owners): array
    {
        if ([] === $owners) {
            return [];
        }
        /** @var list<array{id: string, total: int|string}> $rows */
        $rows = $this->em->createQuery(\sprintf($dql, $class))->setParameter('owners', $owners)->getArrayResult();
        $counts = [];
        foreach ($rows as $row) {
            $counts[$row['id']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * @template T of VolunteerAvailability|ShiftWish|ShiftAssignment
     *
     * @param list<T> $rows
     *
     * @return array<string, list<T>>
     */
    private static function byVolunteer(array $rows): array
    {
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row->volunteer->id->toRfc4122()][] = $row;
        }

        return $grouped;
    }
}

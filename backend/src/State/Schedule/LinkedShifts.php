<?php

declare(strict_types=1);

namespace App\State\Schedule;

use App\ApiResource\Schedule\LinkedShiftDecisionInput;
use App\Domain\Schedule\OverlapRule;
use App\Entity\Enum\AssignmentStatus;
use App\Entity\Session;
use App\Entity\ShiftAssignment;
use App\Entity\VolunteerShift;
use App\Security\Http\ApiProblemException;
use App\Security\Http\Violations;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Créneaux bénévoles **liés** à une séance (« en renfort de… », BENO-R2) quand la séance bouge ou
 * disparaît (PROG-08, PROG-09) : pour chacun, décaler du même écart, laisser tel quel, ou retirer
 * le lien. Le lien n'impose ni horaire ni emplacement.
 */
final readonly class LinkedShifts
{
    public const string SHIFT = 'shift';
    public const string KEEP = 'keep';
    public const string UNLINK = 'unlink';

    private const array ACTIVE = [AssignmentStatus::Assigned, AssignmentStatus::Present, AssignmentStatus::Done];

    public function __construct(private EntityManagerInterface $em)
    {
    }

    /**
     * @return list<array{shift: VolunteerShift, assigned: int}> chronologiques
     */
    public function of(Session $session): array
    {
        /** @var list<VolunteerShift> $shifts */
        $shifts = $this->em->createQueryBuilder()
            ->select('s', 'p')->from(VolunteerShift::class, 's')->join('s.post', 'p')
            ->where('s.session = :session')->setParameter('session', $session)
            ->orderBy('s.startsAt', 'ASC')->addOrderBy('s.id', 'ASC')
            ->getQuery()->getResult();
        $rows = [];
        foreach ($shifts as $shift) {
            $rows[] = ['shift' => $shift, 'assigned' => \count($this->activeAssignments($shift))];
        }

        return $rows;
    }

    /**
     * Nombre de bénévoles affectés (affectations actives) aux créneaux liés de chaque séance.
     *
     * @param list<Session> $sessions
     *
     * @return array<string, int>
     */
    public function volunteerCounts(array $sessions): array
    {
        if ([] === $sessions) {
            return [];
        }
        /** @var list<array{session: string, total: int|string}> $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('IDENTITY(s.session) AS session', 'COUNT(DISTINCT IDENTITY(a.volunteer)) AS total')
            ->from(ShiftAssignment::class, 'a')->join('a.shift', 's')
            ->where('s.session IN (:sessions) AND a.status IN (:active)')
            ->setParameter('sessions', $sessions)->setParameter('active', self::ACTIVE)
            ->groupBy('s.session')->getQuery()->getArrayResult();
        $counts = [];
        foreach ($rows as $row) {
            $counts[$row['session']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * Applique les décisions prises pour les créneaux liés d'une séance déplacée de `$delta`
     * secondes. Un créneau lié sans décision est laissé tel quel.
     *
     * @param list<LinkedShiftDecisionInput> $decisions
     *
     * @return list<VolunteerShift> créneaux dont l'horaire a changé (leurs bénévoles sont à prévenir)
     *
     * @throws ApiProblemException 409 `assignment_overlap` si un décalage crée un chevauchement pour un bénévole affecté
     */
    public function apply(Session $session, array $decisions, int $delta, string $field = 'linkedShifts'): array
    {
        $linked = [];
        foreach ($this->of($session) as $row) {
            $linked[$row['shift']->id->toRfc4122()] = $row['shift'];
        }

        /** @var array<string, array{VolunteerShift, \DateTimeImmutable, \DateTimeImmutable}> $planned horaires d'arrivée */
        $planned = [];
        $unlinked = [];
        $seen = [];
        foreach ($decisions as $index => $decision) {
            $id = $decision->shiftId->toRfc4122();
            $shift = $linked[$id] ?? null;
            if (null === $shift) {
                // SEC-07 : un créneau qui n'est pas lié à CETTE séance n'est jamais touché.
                Violations::fail([\sprintf('%s[%d].shiftId', $field, $index) => 'shift.unknown']);
            }
            if (isset($seen[$id])) {
                Violations::fail([\sprintf('%s[%d].shiftId', $field, $index) => 'shift.duplicate']);
            }
            $seen[$id] = true;
            if (self::UNLINK === $decision->action) {
                $unlinked[] = $shift;
            } elseif (self::SHIFT === $decision->action && 0 !== $delta) {
                $planned[$id] = [$shift, $shift->startsAt->modify(\sprintf('%+d seconds', $delta)), $shift->endsAt->modify(\sprintf('%+d seconds', $delta))];
            }
        }

        // Tout se compare aux horaires **d'arrivée** : deux créneaux décalés ensemble gardent leur écart.
        $conflicts = [];
        foreach ($planned as $id => [$shift, $startsAt, $endsAt]) {
            foreach ($this->activeAssignments($shift) as $assignment) {
                foreach ($this->otherShifts($assignment) as $other) {
                    [, $otherStartsAt, $otherEndsAt] = $planned[$other->id->toRfc4122()] ?? [$other, $other->startsAt, $other->endsAt];
                    if (OverlapRule::timesIntersect($startsAt, $endsAt, $otherStartsAt, $otherEndsAt)) {
                        $conflicts[$id] = ['shiftId' => $id, 'postName' => $shift->post->name];
                    }
                }
            }
        }
        if ([] !== $conflicts) {
            throw ApiProblemException::conflict('assignment_overlap', 'Décaler ces créneaux bénévoles créerait un chevauchement pour un bénévole affecté.', ['shifts' => array_values($conflicts)]);
        }

        foreach ($unlinked as $shift) {
            $shift->session = null;
        }
        $shifted = [];
        foreach ($planned as [$shift, $startsAt, $endsAt]) {
            $shift->startsAt = $startsAt;
            $shift->endsAt = $endsAt;
            $shifted[] = $shift;
        }

        return $shifted;
    }

    /**
     * Autres créneaux où le bénévole de cette affectation est attendu.
     *
     * @return list<VolunteerShift>
     */
    private function otherShifts(ShiftAssignment $assignment): array
    {
        /** @var list<ShiftAssignment> $others */
        $others = $this->em->createQueryBuilder()
            ->select('o', 's')->from(ShiftAssignment::class, 'o')->join('o.shift', 's')
            ->where('o.volunteer = :volunteer AND o.status IN (:active) AND o.shift <> :shift')
            ->setParameter('volunteer', $assignment->volunteer)->setParameter('active', self::ACTIVE)->setParameter('shift', $assignment->shift)
            ->getQuery()->getResult();

        return array_map(static fn (ShiftAssignment $o): VolunteerShift => $o->shift, $others);
    }

    /**
     * BENO-R2 : le lien disparaît sans supprimer le créneau quand la séance est annulée.
     *
     * @return list<VolunteerShift> créneaux dont le lien a été retiré
     */
    public function unlinkAll(Session $session): array
    {
        $shifts = [];
        foreach ($this->of($session) as $row) {
            $row['shift']->session = null;
            $shifts[] = $row['shift'];
        }

        return $shifts;
    }

    /**
     * @return list<ShiftAssignment>
     */
    private function activeAssignments(VolunteerShift $shift): array
    {
        /** @var list<ShiftAssignment> $assignments */
        $assignments = $this->em->createQueryBuilder()
            ->select('a')->from(ShiftAssignment::class, 'a')
            ->where('a.shift = :shift AND a.status IN (:active)')
            ->setParameter('shift', $shift)->setParameter('active', self::ACTIVE)
            ->getQuery()->getResult();

        return $assignments;
    }
}

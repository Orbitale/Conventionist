<?php

declare(strict_types=1);

namespace App\State\Volunteer;

use App\Domain\Volunteer\AssignmentTransitions;
use App\Domain\Volunteer\Coverage;
use App\Domain\Volunteer\Period;
use App\Entity\Enum\AssignmentOrigin;
use App\Entity\Enum\AssignmentStatus;
use App\Entity\Enum\VolunteerStatus;
use App\Entity\Enum\WishStatus;
use App\Entity\ShiftAssignment;
use App\Entity\ShiftWish;
use App\Entity\User;
use App\Entity\Volunteer;
use App\Entity\VolunteerAvailability;
use App\Entity\VolunteerShift;
use App\Security\Http\ApiProblemException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Affectation d'un bénévole à un créneau (BENO-07, BEN-06, SEC-14) : les quatre contrôles, chacun
 * avec son code — candidature acceptée, pas de chevauchement avec ses autres affectations actives,
 * capacité, disponibilités déclarées (seul contrôle forçable, par un gestionnaire ou un
 * responsable). Toutes les méthodes s'appellent sous `StaffingLock`.
 */
final readonly class ShiftAssigner
{
    public function __construct(private EntityManagerInterface $em, private VolunteerReader $reader, private ClockInterface $clock)
    {
    }

    public function assign(VolunteerShift $shift, Volunteer $volunteer, ?User $by, bool $force = false, ?ShiftWish $wish = null, bool $selfService = false): ShiftAssignment
    {
        if (VolunteerStatus::Accepted !== $volunteer->status) {
            throw ApiProblemException::conflict('volunteer_not_accepted', 'La candidature n\'est pas acceptée.', ['volunteerStatus' => $volunteer->status->value]);
        }

        $this->assertFits($shift, $volunteer, $selfService);

        $available = $this->isAvailable($volunteer, $shift->startsAt, $shift->endsAt);
        if (!$available && !$force) {
            throw ApiProblemException::conflict('outside_availability', 'Ce créneau sort des disponibilités déclarées.', ['forceable' => !$selfService]);
        }

        $assignment = new ShiftAssignment($shift, $volunteer, $selfService ? AssignmentOrigin::SelfService : AssignmentOrigin::Manager, $this->clock->now());
        $assignment->createdBy = $by;
        $assignment->availabilityForced = !$available;
        if (null !== $wish) {
            $assignment->wish = $wish;
            $wish->status = WishStatus::Accepted;
            $wish->decidedAt = $this->clock->now();
        }
        $this->em->persist($assignment);
        $this->em->flush();

        return $assignment;
    }

    /** Une affectation `absente` redevient active : mêmes contrôles de chevauchement et de capacité. */
    public function assertStillFits(ShiftAssignment $assignment): void
    {
        $this->assertFits($assignment->shift, $assignment->volunteer, false);
    }

    private function assertFits(VolunteerShift $shift, Volunteer $volunteer, bool $selfService): void
    {
        $clashes = $this->clashes($volunteer, $shift->startsAt, $shift->endsAt);
        if ([] !== $clashes) {
            throw ApiProblemException::conflict('assignment_overlap', 'Cette personne est déjà affectée à un créneau qui se recoupe.', ['conflicts' => array_map(self::describe(...), $clashes)]);
        }

        $filled = $this->reader->filled([$shift])[$shift->id->toRfc4122()] ?? 0;
        if (!Coverage::hasRoom($shift->maxVolunteers, $filled)) {
            // BENO-R4 : un bénévole ne lit jamais ni maximum ni effectif.
            throw ApiProblemException::conflict('shift_full', 'Ce créneau est complet.', $selfService ? [] : ['maxVolunteers' => $shift->maxVolunteers, 'filled' => $filled]);
        }
    }

    /**
     * Nouvel horaire d'un créneau : refusé, avec la liste, s'il crée un chevauchement pour un
     * bénévole déjà affecté. Les disponibilités ne bloquent pas : l'affectation existe déjà.
     *
     * @return bool vrai si l'horaire a changé
     */
    public function reschedule(VolunteerShift $shift, \DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt): bool
    {
        if ($shift->startsAt->getTimestamp() === $startsAt->getTimestamp() && $shift->endsAt->getTimestamp() === $endsAt->getTimestamp()) {
            return false;
        }
        $conflicts = [];
        foreach ($this->reader->activeAssignments($shift) as $assignment) {
            foreach ($this->clashes($assignment->volunteer, $startsAt, $endsAt, $shift) as $clash) {
                $conflicts[] = self::describe($clash);
            }
        }
        if ([] !== $conflicts) {
            throw ApiProblemException::conflict('assignment_overlap', 'Ce nouvel horaire crée un chevauchement pour un bénévole affecté.', ['conflicts' => $conflicts]);
        }
        $shift->startsAt = $startsAt;
        $shift->endsAt = $endsAt;

        return true;
    }

    /**
     * Fin d'une affectation non pointée. Retirée par un gestionnaire, son souhait redevient `à
     * traiter` (BENO-R5) ; désistée par la personne, son souhait est retiré avec elle.
     *
     * @param AssignmentStatus::Removed|AssignmentStatus::Resigned $status
     */
    public function end(ShiftAssignment $assignment, AssignmentStatus $status): void
    {
        if (!AssignmentTransitions::canEnd($assignment->status)) {
            throw ApiProblemException::conflict('invalid_state', 'L\'affectation n\'est plus à l\'état « affectée ».', ['status' => $assignment->status->value]);
        }
        $assignment->status = $status;
        $wish = $assignment->wish;
        if (null !== $wish && WishStatus::Accepted === $wish->status) {
            $removed = AssignmentStatus::Removed === $status;
            $wish->status = $removed ? WishStatus::Pending : WishStatus::Withdrawn;
            $wish->decidedAt = $removed ? null : $this->clock->now();
        }
    }

    /**
     * Affectations encore à l'état « affectée » d'une fiche.
     *
     * @return list<ShiftAssignment>
     */
    public function notCheckedIn(Volunteer $volunteer): array
    {
        return array_values(array_filter($this->reader->assignments([$volunteer])[$volunteer->id->toRfc4122()] ?? [], static fn (ShiftAssignment $a): bool => AssignmentStatus::Assigned === $a->status));
    }

    /**
     * @return array{assignmentId: string, volunteerId: string, volunteerName: string, shiftId: string, postName: string, startsAt: string, endsAt: string}
     */
    public static function describe(ShiftAssignment $assignment): array
    {
        $shift = $assignment->shift;

        return [
            'assignmentId' => $assignment->id->toRfc4122(),
            'volunteerId' => $assignment->volunteer->id->toRfc4122(),
            'volunteerName' => $assignment->volunteer->name,
            'shiftId' => $shift->id->toRfc4122(),
            'postName' => $shift->post->name,
            'startsAt' => VolunteerView::local($shift->startsAt, $shift->event)->format(\DATE_ATOM),
            'endsAt' => VolunteerView::local($shift->endsAt, $shift->event)->format(\DATE_ATOM),
        ];
    }

    /**
     * @return list<ShiftAssignment>
     */
    private function clashes(Volunteer $volunteer, \DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt, ?VolunteerShift $except = null): array
    {
        $clashes = [];
        foreach ($this->reader->assignments([$volunteer])[$volunteer->id->toRfc4122()] ?? [] as $assignment) {
            if ($assignment->shift !== $except && AssignmentTransitions::isActive($assignment->status) && Period::overlaps($assignment->shift->startsAt, $assignment->shift->endsAt, $startsAt, $endsAt)) {
                $clashes[] = $assignment;
            }
        }

        return $clashes;
    }

    private function isAvailable(Volunteer $volunteer, \DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt): bool
    {
        $ranges = array_map(static fn (VolunteerAvailability $a): array => [$a->startsAt, $a->endsAt], $this->reader->availabilities([$volunteer])[$volunteer->id->toRfc4122()] ?? []);

        return Period::isAvailable($ranges, $startsAt, $endsAt);
    }
}

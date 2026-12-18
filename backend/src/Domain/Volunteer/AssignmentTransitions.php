<?php

declare(strict_types=1);

namespace App\Domain\Volunteer;

use App\Entity\Enum\AssignmentStatus;

/**
 * Cycle d'une affectation (BENO-R5) : `affectée` → `présent` (arrivée) → `terminée` (départ) ;
 * `absent` ; `désistée` (par le bénévole) ; `retirée` (par un gestionnaire).
 *
 * Tout ce qui n'est pas écrit est refusé (Q-b13) : une affectation pointée ou absente ne se retire
 * pas et ne se repointe pas, elle se corrige d'abord par « réinitialiser le pointage ».
 */
final class AssignmentTransitions
{
    /** États qui comptent dans l'effectif d'un créneau et dans l'emploi du temps d'une personne. */
    public const array ACTIVE = [AssignmentStatus::Assigned, AssignmentStatus::Present, AssignmentStatus::Done];

    /** États d'une personne attendue ou venue : ce que voit l'animateur de la séance liée. */
    public const array EXPECTED = [AssignmentStatus::Assigned, AssignmentStatus::Present, AssignmentStatus::Done, AssignmentStatus::Absent];

    public static function isActive(AssignmentStatus $status): bool
    {
        return \in_array($status, self::ACTIVE, true);
    }

    /** Retrait par un gestionnaire, désistement, retrait de la candidature. */
    public static function canEnd(AssignmentStatus $status): bool
    {
        return AssignmentStatus::Assigned === $status;
    }

    public static function canCheckIn(AssignmentStatus $status): bool
    {
        return AssignmentStatus::Assigned === $status;
    }

    public static function canCheckOut(AssignmentStatus $status): bool
    {
        return AssignmentStatus::Present === $status;
    }

    public static function canMarkAbsent(AssignmentStatus $status): bool
    {
        return AssignmentStatus::Assigned === $status;
    }

    public static function canReset(AssignmentStatus $status): bool
    {
        return \in_array($status, [AssignmentStatus::Present, AssignmentStatus::Done, AssignmentStatus::Absent], true);
    }
}

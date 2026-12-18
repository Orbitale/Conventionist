<?php

declare(strict_types=1);

namespace App\Domain\Volunteer;

use App\Entity\Enum\VolunteerStatus;

/**
 * Cycle d'une candidature (BENO-R5) : `à confirmer` → `en attente` → `acceptée` ou `refusée` ;
 * `retirée` par la personne. Une candidature refusée se remet d'abord en attente.
 */
final class ApplicationTransitions
{
    /** Candidature en cours : occupe l'unicité « une par personne et par évènement » (BEN-03). */
    public const array ACTIVE = [VolunteerStatus::PendingConfirmation, VolunteerStatus::Pending, VolunteerStatus::Accepted];

    public static function isActive(VolunteerStatus $status): bool
    {
        return \in_array($status, self::ACTIVE, true);
    }

    public static function canAccept(VolunteerStatus $status): bool
    {
        return VolunteerStatus::Pending === $status;
    }

    public static function canDecline(VolunteerStatus $status): bool
    {
        return VolunteerStatus::Pending === $status || VolunteerStatus::Accepted === $status;
    }

    public static function canReset(VolunteerStatus $status): bool
    {
        return VolunteerStatus::Accepted === $status || VolunteerStatus::Declined === $status;
    }

    public static function canWithdraw(VolunteerStatus $status): bool
    {
        return self::isActive($status);
    }

    /** Une candidature refusée ou retirée n'est plus modifiable par son titulaire (Q-b15). */
    public static function isEditable(VolunteerStatus $status): bool
    {
        return self::isActive($status);
    }
}

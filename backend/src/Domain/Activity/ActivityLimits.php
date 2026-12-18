<?php

declare(strict_types=1);

namespace App\Domain\Activity;

/**
 * Plafonds des activités (SECURITY annexe A ; PROP-02, PROP-03).
 */
final class ActivityLimits
{
    public const int ACTIVITIES_PER_ACCOUNT = 20;
    public const int CO_HOSTS_PER_ACTIVITY = 10;

    public static function canCreate(int $hosted): bool
    {
        return $hosted < self::ACTIVITIES_PER_ACCOUNT;
    }

    /**
     * 10 co-animateurs en plus du premier animateur.
     */
    public static function canAddHost(int $hosts): bool
    {
        return $hosts < self::CO_HOSTS_PER_ACTIVITY + 1;
    }

    /**
     * PROP-03 : le dernier animateur ne peut pas être retiré.
     */
    public static function canRemoveHost(int $hosts): bool
    {
        return $hosts > 1;
    }
}

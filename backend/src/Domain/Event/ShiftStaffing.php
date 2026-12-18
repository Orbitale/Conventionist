<?php

declare(strict_types=1);

namespace App\Domain\Event;

/**
 * BENO-04 appliqué au tableau de bord et à l'alerte `shift_understaffed` (EVT-03, EVT-10) :
 * manque = max(0, minimum − pourvus) ; heures à pourvoir = Σ manque × durée, à 2 décimales.
 */
final class ShiftStaffing
{
    public static function missing(int $minimum, int $assigned): int
    {
        return max(0, $minimum - $assigned);
    }

    /**
     * @param iterable<array{minimum: int, assigned: int, startsAt: \DateTimeImmutable, endsAt: \DateTimeImmutable}> $shifts
     */
    public static function hoursToFill(iterable $shifts): float
    {
        $seconds = 0;
        foreach ($shifts as $shift) {
            $seconds += self::missing($shift['minimum'], $shift['assigned']) * max(0, $shift['endsAt']->getTimestamp() - $shift['startsAt']->getTimestamp());
        }

        return round($seconds / 3600, 2);
    }
}

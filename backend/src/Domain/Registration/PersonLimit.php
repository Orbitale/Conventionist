<?php

declare(strict_types=1);

namespace App\Domain\Registration;

use App\Domain\Schedule\OverlapRule;

/**
 * Plafonds par personne — compte ou adresse (INS-11) : 20 inscriptions actives par évènement, et au
 * plus N places **au même instant** sur des séances qui se chevauchent (réglage EVT-05).
 */
final class PersonLimit
{
    public const int ACTIVE_PER_EVENT = 20;

    public static function canRegister(int $activeRegistrations): bool
    {
        return $activeRegistrations < self::ACTIVE_PER_EVENT;
    }

    /**
     * Plus grand nombre de places déjà détenues à un même instant de la période. Des séances
     * contiguës, ou qui recoupent la période sans se recouper entre elles, ne s'additionnent pas.
     *
     * @param list<array{\DateTimeImmutable, \DateTimeImmutable, int}> $held début, fin, places de chaque inscription active
     */
    public static function peak(\DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt, array $held): int
    {
        $overlapping = array_values(array_filter($held, static fn (array $h): bool => OverlapRule::timesIntersect($startsAt, $endsAt, $h[0], $h[1])));
        $peak = 0;
        // Le maximum est atteint au début de la période ou au début d'une des séances.
        foreach ([$startsAt, ...array_column($overlapping, 0)] as $instant) {
            if ($instant < $startsAt) {
                continue;
            }
            $seats = 0;
            foreach ($overlapping as [$from, $to, $size]) {
                if ($from <= $instant && $instant < $to) {
                    $seats += $size;
                }
            }
            $peak = max($peak, $seats);
        }

        return $peak;
    }
}

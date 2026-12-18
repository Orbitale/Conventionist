<?php

declare(strict_types=1);

namespace App\Domain\Schedule;

/**
 * PROG-03 — créneaux en série : pour chaque jour, des créneaux de durée fixe séparés par une
 * pause, entre une heure locale de début et une heure locale de fin. Les durées sont en temps
 * réel : un jour de changement d'heure produit un créneau de plus ou de moins.
 */
final class SlotSeries
{
    public const string NONEXISTENT_TIME = 'time.nonexistent';
    public const string EMPTY_RANGE = 'range.invalid';

    /**
     * @param list<string> $days jours `AAAA-MM-JJ` dans le fuseau donné
     *
     * @return list<array{\DateTimeImmutable, \DateTimeImmutable}> périodes [début, fin], chronologiques par jour
     *
     * @throws \DomainException code `time.nonexistent` (heure absente ce jour-là) ou `range.invalid` (fin ≤ début)
     */
    public static function plan(array $days, string $dayStart, string $dayEnd, int $durationMinutes, int $breakMinutes, string $timezone): array
    {
        if ($durationMinutes < 1 || $breakMinutes < 0) {
            throw new \DomainException(self::EMPTY_RANGE);
        }

        $periods = [];
        foreach ($days as $day) {
            $from = EventDays::localInstant($day, $dayStart, $timezone);
            $to = EventDays::localInstant($day, $dayEnd, $timezone);
            if (null === $from || null === $to) {
                throw new \DomainException(self::NONEXISTENT_TIME);
            }
            if ($to <= $from) {
                throw new \DomainException(self::EMPTY_RANGE);
            }
            for ($start = $from;; $start = $end->modify(\sprintf('+%d minutes', $breakMinutes))) {
                $end = $start->modify(\sprintf('+%d minutes', $durationMinutes));
                if ($end > $to) {
                    break;
                }
                $periods[] = [$start, $end];
            }
        }

        return $periods;
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Volunteer;

/**
 * Comparaisons de plages horaires [début, fin[ du bénévolat : recoupement strict (deux créneaux
 * bout à bout ne se chevauchent pas), disponibilités déclarées, fenêtre de pointage, durées.
 */
final class Period
{
    /** Pointage par l'animateur : ± 2 h autour du créneau (SECURITY, annexe A). */
    public const int HOST_WINDOW_SECONDS = 7200;
    /** Un désistement à moins de 24 h du créneau part sans attendre le résumé (NOTIF-06). */
    public const int URGENT_RESIGNATION_SECONDS = 86400;
    /** Durée maximale d'un créneau ou d'une plage proposée. */
    public const int MAX_SECONDS = 7 * 86400;

    public static function overlaps(\DateTimeImmutable $aStart, \DateTimeImmutable $aEnd, \DateTimeImmutable $bStart, \DateTimeImmutable $bEnd): bool
    {
        return $aStart < $bEnd && $bStart < $aEnd;
    }

    /**
     * Vrai si la réunion des disponibilités contient toute la plage. Des plages bout à bout ou qui
     * se recoupent n'en font qu'une. Qui n'a rien déclaré n'a posé aucune contrainte.
     *
     * @param list<array{\DateTimeImmutable, \DateTimeImmutable}> $availabilities
     */
    public static function isAvailable(array $availabilities, \DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt): bool
    {
        if ([] === $availabilities) {
            return true;
        }
        usort($availabilities, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $reached = $startsAt;
        foreach ($availabilities as [$from, $to]) {
            if ($from <= $reached && $to > $reached) {
                $reached = $to;
            }
        }

        return $reached >= $endsAt;
    }

    /**
     * @return array{\DateTimeImmutable, \DateTimeImmutable} ouverture et fermeture du pointage par l'animateur
     */
    public static function hostWindow(\DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt): array
    {
        return [$startsAt->modify(\sprintf('-%d seconds', self::HOST_WINDOW_SECONDS)), $endsAt->modify(\sprintf('+%d seconds', self::HOST_WINDOW_SECONDS))];
    }

    public static function inHostWindow(\DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt, \DateTimeImmutable $now): bool
    {
        [$opensAt, $closesAt] = self::hostWindow($startsAt, $endsAt);

        return $now >= $opensAt && $now <= $closesAt;
    }

    public static function isUrgentResignation(\DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt, \DateTimeImmutable $now): bool
    {
        return $now < $endsAt && $startsAt->getTimestamp() - $now->getTimestamp() < self::URGENT_RESIGNATION_SECONDS;
    }

    /**
     * Somme de durées en heures, à 2 décimales.
     *
     * @param iterable<array{\DateTimeImmutable, \DateTimeImmutable}> $periods
     */
    public static function hours(iterable $periods): float
    {
        $seconds = 0;
        foreach ($periods as [$start, $end]) {
            $seconds += max(0, $end->getTimestamp() - $start->getTimestamp());
        }

        return round($seconds / 3600, 2);
    }

    /**
     * Code de violation d'une plage, ou nul si elle est valable.
     */
    public static function violation(\DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt): ?string
    {
        return match (true) {
            $endsAt <= $startsAt => 'range.invalid',
            $endsAt->getTimestamp() - $startsAt->getTimestamp() > self::MAX_SECONDS => 'range.too_long',
            default => null,
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Schedule;

/**
 * Jours d'un évènement dans **son** fuseau (PROG-R4, RT-01, PUB-03). Un jour est une chaîne
 * `AAAA-MM-JJ` ; ses bornes sont les deux minuits locaux qui l'encadrent, convertis en instants :
 * un jour de changement d'heure dure donc 23 h ou 25 h. Une séance figure au jour de son début,
 * même si elle passe minuit.
 */
final class EventDays
{
    public static function isValidDay(string $day): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC'));

        return false !== $parsed && $parsed->format('Y-m-d') === $day;
    }

    /**
     * Jour local d'un instant.
     */
    public static function dayOf(\DateTimeImmutable $instant, string $timezone): string
    {
        return $instant->setTimezone(new \DateTimeZone($timezone))->format('Y-m-d');
    }

    /**
     * Jours couverts par [début, fin[ : un évènement qui finit à minuit pile n'entame pas le jour
     * suivant.
     *
     * @return list<string>
     */
    public static function days(\DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt, string $timezone): array
    {
        $zone = new \DateTimeZone($timezone);
        $first = $startsAt->setTimezone($zone)->setTime(0, 0);
        $last = ($endsAt > $startsAt ? $endsAt->modify('-1 second') : $startsAt)->setTimezone($zone)->format('Y-m-d');

        $days = [];
        for ($day = $first; $day->format('Y-m-d') <= $last && \count($days) < 366; $day = $day->modify('+1 day')) {
            $days[] = $day->format('Y-m-d');
        }

        return $days;
    }

    /**
     * Bornes d'un jour local : [minuit, minuit suivant[, en UTC.
     *
     * @return array{\DateTimeImmutable, \DateTimeImmutable}
     */
    public static function bounds(string $day, string $timezone): array
    {
        if (!self::isValidDay($day)) {
            throw new \InvalidArgumentException(\sprintf('Jour invalide : « %s ».', $day));
        }
        $utc = new \DateTimeZone('UTC');
        $start = new \DateTimeImmutable($day.' 00:00:00', new \DateTimeZone($timezone));
        $end = $start->modify('+1 day')->setTime(0, 0);

        return [$start->setTimezone($utc), $end->setTimezone($utc)];
    }

    /**
     * Vrai si un objet commençant à cet instant figure à ce jour.
     */
    public static function startsOn(\DateTimeImmutable $startsAt, string $day, string $timezone): bool
    {
        return self::dayOf($startsAt, $timezone) === $day;
    }

    /**
     * Instant d'une heure locale `HH:MM` d'un jour. Renvoie nul si l'heure n'existe pas ce jour-là
     * (passage à l'heure d'été, RT-01). Pour une heure répétée (retour à l'heure d'hiver), la
     * première occurrence est retenue.
     */
    public static function localInstant(string $day, string $time, string $timezone): ?\DateTimeImmutable
    {
        if (!self::isValidDay($day) || 1 !== preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
            return null;
        }
        $local = new \DateTimeImmutable($day.' '.$time.':00', new \DateTimeZone($timezone));
        if ($local->format('Y-m-d H:i') !== $day.' '.$time) {
            return null;
        }

        // Heure répétée (retour à l'heure d'hiver) : la première occurrence, une heure plus tôt.
        $earlier = $local->setTimestamp($local->getTimestamp() - 3600);
        if ($earlier->format('Y-m-d H:i') === $day.' '.$time) {
            $local = $earlier;
        }

        return $local->setTimezone(new \DateTimeZone('UTC'));
    }

    /**
     * Même heure locale dans un autre fuseau (changement de fuseau d'un brouillon, EVT-04).
     */
    public static function keepLocalTime(\DateTimeImmutable $instant, string $fromTimezone, string $toTimezone): \DateTimeImmutable
    {
        $local = $instant->setTimezone(new \DateTimeZone($fromTimezone))->format('Y-m-d H:i:s');

        return (new \DateTimeImmutable($local, new \DateTimeZone($toTimezone)))->setTimezone(new \DateTimeZone('UTC'));
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Registration;

/**
 * Anti-blocage de la jauge (INS-11) : places retenues par des inscriptions « à confirmer ».
 */
final class PendingSeats
{
    /** Durée de retenue des places avant confirmation (INS-03). */
    public const string LIFETIME = 'PT15M';
    public const int PER_CLIENT_AND_SESSION = 1;
    public const int PER_CLIENT_AND_EVENT = 3;

    /**
     * Le plus grand de 2 places ou 20 % de la jauge ; nul (aucune limite) si la jauge est illimitée.
     */
    public static function limit(?int $capacity): ?int
    {
        return null === $capacity ? null : max(2, intdiv($capacity, 5));
    }

    public static function allows(?int $capacity, int $pendingSeats, int $partySize): bool
    {
        $limit = self::limit($capacity);

        return null === $limit || $pendingSeats + $partySize <= $limit;
    }

    public static function clientAllowed(int $onSession, int $onEvent): bool
    {
        return $onSession < self::PER_CLIENT_AND_SESSION && $onEvent < self::PER_CLIENT_AND_EVENT;
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Schedule;

/**
 * Jauge d'une séance (INS-02, PROG-06, PROG-07). Une jauge nulle signifie « illimitée ».
 */
final class Seats
{
    public const int DEFAULT_GROUP_SIZE = 10;

    /**
     * Places restantes publiques : max(0, jauge − places prises) ; nul si la jauge est illimitée.
     */
    public static function left(?int $capacity, int $taken): ?int
    {
        return null === $capacity ? null : max(0, $capacity - $taken);
    }

    public static function isFull(?int $capacity, int $taken): bool
    {
        return null !== $capacity && $taken >= $capacity;
    }

    /**
     * PROG-07 : la jauge ne descend pas sous les places déjà prises.
     */
    public static function capacityAllowed(?int $capacity, int $taken): bool
    {
        return null === $capacity || $capacity >= $taken;
    }

    /**
     * Taille maximale d'un groupe : celle demandée, plafonnée à la jauge, jamais sous 1.
     */
    public static function groupSize(int $requested, ?int $capacity): int
    {
        $size = max(1, $requested);

        return null === $capacity ? $size : max(1, min($size, $capacity));
    }

    /**
     * Séance commencée ou passée (PROG-R5) : ni déplaçable, ni annulable.
     */
    public static function hasStarted(\DateTimeImmutable $startsAt, \DateTimeImmutable $now): bool
    {
        return $now >= $startsAt;
    }
}

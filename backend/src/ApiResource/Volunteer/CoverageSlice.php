<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use Symfony\Component\Uid\Uuid;

/**
 * Tranche de 30 minutes d'un poste.
 */
final readonly class CoverageSlice
{
    public function __construct(
        public Uuid $postId,
        public \DateTimeImmutable $startsAt,
        /** Somme des minimums des créneaux couvrant la tranche. */
        public int $needed,
        public int $filled,
    ) {
    }
}

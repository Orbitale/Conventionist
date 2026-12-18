<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

final readonly class ShiftCheckInput
{
    public function __construct(
        /** Heure pointée ; l'heure du serveur si absente. */
        public ?\DateTimeImmutable $at = null,
    ) {
    }
}

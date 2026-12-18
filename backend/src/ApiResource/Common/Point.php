<?php

declare(strict_types=1);

namespace App\ApiResource\Common;

/**
 * Point en coordonnées relatives (0–1) de l'image du plan.
 */
final readonly class Point
{
    public function __construct(
        public float $x,
        public float $y,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Badge;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Rectangle en millimètres, origine en haut à gauche de la page.
 */
#[Exclude]
final readonly class Box
{
    public function __construct(
        public float $x,
        public float $y,
        public float $width,
        public float $height,
    ) {
    }

    public function right(): float
    {
        return $this->x + $this->width;
    }

    public function bottom(): float
    {
        return $this->y + $this->height;
    }
}

<?php

declare(strict_types=1);

namespace App\ApiResource\Common;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class PointInput
{
    public function __construct(
        #[Assert\Range(min: 0, max: 1)]
        public float $x,
        #[Assert\Range(min: 0, max: 1)]
        public float $y,
    ) {
    }
}

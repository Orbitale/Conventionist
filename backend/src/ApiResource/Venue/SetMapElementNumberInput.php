<?php

declare(strict_types=1);

namespace App\ApiResource\Venue;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class SetMapElementNumberInput
{
    public function __construct(
        #[Assert\Range(min: 1, max: 9999)]
        public int $number,
        #[Assert\Positive]
        public int $version,
        /** Si le numéro est pris : l'échanger avec l'élément qui le porte (PLAN-08). */
        public bool $swap = false,
    ) {
    }
}

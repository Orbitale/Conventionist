<?php

declare(strict_types=1);

namespace App\ApiResource\Badge;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class GenerateBlankBadgesInput
{
    public function __construct(
        #[Assert\Range(min: 1, max: 500)]
        public int $count,
    ) {
    }
}

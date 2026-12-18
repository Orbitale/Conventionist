<?php

declare(strict_types=1);

namespace App\ApiResource\Common;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class MovePositionInput
{
    public function __construct(
        /** Rang parmi les frères, à partir de 0. */
        #[Assert\PositiveOrZero]
        public int $position,
        #[Assert\Positive]
        public int $version,
    ) {
    }
}

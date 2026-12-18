<?php

declare(strict_types=1);

namespace App\ApiResource\Venue;

use App\ApiResource\Common\PointInput;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class UpdateMapElementInput
{
    /**
     * @param list<PointInput> $points
     */
    public function __construct(
        #[Assert\Valid]
        #[Assert\Count(min: 1, max: 50)]
        public array $points,
        #[Assert\Positive]
        public int $version,
        public bool $labelHidden = false,
    ) {
    }
}

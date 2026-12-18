<?php

declare(strict_types=1);

namespace App\ApiResource\Event;

use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class ChangeEventVenueInput
{
    public function __construct(
        public Uuid $venueId,
        #[Assert\Positive]
        public int $version,
    ) {
    }
}

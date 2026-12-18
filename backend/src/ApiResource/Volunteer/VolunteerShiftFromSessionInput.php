<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class VolunteerShiftFromSessionInput
{
    public function __construct(
        public Uuid $sessionId,
        #[Assert\Range(min: 0, max: 720)]
        public int $minutesBefore = 0,
        #[Assert\Range(min: 0, max: 720)]
        public int $minutesAfter = 0,
        #[Assert\Range(min: 0, max: 10000)]
        public int $minVolunteers = 1,
        #[Assert\Range(min: 0, max: 10000)]
        public ?int $maxVolunteers = null,
        public bool $selfService = false,
    ) {
    }
}

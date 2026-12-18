<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use App\ApiResource\Common\Rules;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class VolunteerShiftBatchInput
{
    /**
     * @param list<string> $days
     */
    public function __construct(
        #[Assert\Count(min: 1, max: 31)]
        #[Assert\All([new Assert\Date()])]
        public array $days,
        #[Assert\Regex(pattern: Rules::TIME, message: 'time.invalid')]
        public string $dayStart,
        #[Assert\Regex(pattern: Rules::TIME, message: 'time.invalid')]
        public string $dayEnd,
        #[Assert\Range(min: 5, max: 1440)]
        public int $durationMinutes,
        #[Assert\Range(min: 0, max: 720)]
        public int $breakMinutes = 0,
        #[Assert\Range(min: 0, max: 10000)]
        public int $minVolunteers = 1,
        #[Assert\Range(min: 0, max: 10000)]
        public ?int $maxVolunteers = null,
        public bool $selfService = false,
    ) {
    }
}

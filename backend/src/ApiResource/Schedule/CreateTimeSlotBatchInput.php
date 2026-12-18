<?php

declare(strict_types=1);

namespace App\ApiResource\Schedule;

use App\ApiResource\Common\Rules;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class CreateTimeSlotBatchInput
{
    /**
     * @param list<Uuid>   $locationIds
     * @param list<string> $days
     */
    public function __construct(
        #[Assert\Count(min: 1, max: 100)]
        public array $locationIds,
        #[Assert\Count(min: 1, max: 31)]
        #[Assert\All([new Assert\Date()])]
        public array $days,
        /** Heure locale `HH:MM`. */
        #[Assert\Regex(pattern: Rules::TIME, message: 'time.invalid')]
        public string $dayStart,
        #[Assert\Regex(pattern: Rules::TIME, message: 'time.invalid')]
        public string $dayEnd,
        #[Assert\Range(min: 5, max: 1440)]
        public int $durationMinutes,
        #[Assert\Range(min: 0, max: 720)]
        public int $breakMinutes = 0,
        public bool $exclusive = true,
        public bool $proposable = false,
    ) {
    }
}

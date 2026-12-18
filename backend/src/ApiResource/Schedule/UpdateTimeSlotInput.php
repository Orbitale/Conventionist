<?php

declare(strict_types=1);

namespace App\ApiResource\Schedule;

use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class UpdateTimeSlotInput
{
    /**
     * @param list<LinkedShiftDecisionInput> $linkedShifts
     */
    public function __construct(
        public Uuid $locationId,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        #[Assert\Positive]
        public int $version,
        public bool $exclusive = true,
        public bool $proposable = false,
        #[Assert\Length(max: 2000)]
        public ?string $equipment = null,
        #[Assert\Valid]
        #[Assert\Count(max: 100)]
        public array $linkedShifts = [],
        /** « Prévenir les personnes concernées » (NOTIF-04). */
        public bool $notify = true,
        #[Assert\Length(max: 2000)]
        public ?string $reason = null,
    ) {
    }
}

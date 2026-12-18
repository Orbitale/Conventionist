<?php

declare(strict_types=1);

namespace App\ApiResource\Schedule;

use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class MoveSessionInput
{
    /**
     * @param list<LinkedShiftDecisionInput> $linkedShifts
     */
    public function __construct(
        /** Créneau vide du même évènement. */
        public Uuid $timeSlotId,
        #[Assert\Positive]
        public int $version,
        #[Assert\Valid]
        #[Assert\Count(max: 100)]
        public array $linkedShifts = [],
        public bool $notify = true,
        #[Assert\Length(max: 2000)]
        public ?string $reason = null,
    ) {
    }
}

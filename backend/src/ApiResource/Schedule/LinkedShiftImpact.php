<?php

declare(strict_types=1);

namespace App\ApiResource\Schedule;

use Symfony\Component\Uid\Uuid;

final readonly class LinkedShiftImpact
{
    public function __construct(
        public Uuid $shiftId,
        public string $postName,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public int $assignedCount,
    ) {
    }
}

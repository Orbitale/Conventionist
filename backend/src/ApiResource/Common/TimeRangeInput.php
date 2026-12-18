<?php

declare(strict_types=1);

namespace App\ApiResource\Common;

final readonly class TimeRangeInput
{
    public function __construct(
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
    ) {
    }
}

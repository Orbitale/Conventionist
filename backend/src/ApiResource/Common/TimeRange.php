<?php

declare(strict_types=1);

namespace App\ApiResource\Common;

final readonly class TimeRange
{
    public function __construct(
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
    ) {
    }
}

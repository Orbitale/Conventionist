<?php

declare(strict_types=1);

namespace App\ApiResource\Registration;

final readonly class AttendanceInput
{
    public function __construct(
        public bool $present,
    ) {
    }
}

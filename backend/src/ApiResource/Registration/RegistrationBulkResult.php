<?php

declare(strict_types=1);

namespace App\ApiResource\Registration;

final readonly class RegistrationBulkResult
{
    public function __construct(
        public int $cancelled,
    ) {
    }
}

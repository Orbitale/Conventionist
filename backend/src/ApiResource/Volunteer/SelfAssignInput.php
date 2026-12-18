<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use Symfony\Component\Uid\Uuid;

final readonly class SelfAssignInput
{
    public function __construct(
        public Uuid $shiftId,
    ) {
    }
}

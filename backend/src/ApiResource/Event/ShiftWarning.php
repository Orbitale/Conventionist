<?php

declare(strict_types=1);

namespace App\ApiResource\Event;

use Symfony\Component\Uid\Uuid;

final readonly class ShiftWarning
{
    public function __construct(
        public Uuid $shiftId,
        public string $postName,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
    ) {
    }
}

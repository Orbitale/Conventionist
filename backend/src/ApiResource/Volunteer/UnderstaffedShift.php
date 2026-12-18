<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use Symfony\Component\Uid\Uuid;

final readonly class UnderstaffedShift
{
    public function __construct(
        public Uuid $shiftId,
        public Uuid $postId,
        public string $postName,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public int $minVolunteers,
        public int $filled,
        public int $missing,
    ) {
    }
}

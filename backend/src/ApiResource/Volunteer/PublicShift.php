<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use Symfony\Component\Uid\Uuid;

final readonly class PublicShift
{
    public function __construct(
        public Uuid $id,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        /** « En renfort de ‹activité› ». */
        public ?string $sessionTitle = null,
    ) {
    }
}

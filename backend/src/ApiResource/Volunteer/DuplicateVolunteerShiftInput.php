<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use Symfony\Component\Uid\Uuid;

final readonly class DuplicateVolunteerShiftInput
{
    public function __construct(
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        /** Même poste si absent. */
        public ?Uuid $postId = null,
    ) {
    }
}

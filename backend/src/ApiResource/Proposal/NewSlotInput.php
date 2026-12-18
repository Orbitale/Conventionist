<?php

declare(strict_types=1);

namespace App\ApiResource\Proposal;

use Symfony\Component\Uid\Uuid;

/**
 * Créneau à créer à partir d'une suggestion (PROP-07).
 */
final readonly class NewSlotInput
{
    public function __construct(
        public Uuid $locationId,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public bool $exclusive = true,
    ) {
    }
}

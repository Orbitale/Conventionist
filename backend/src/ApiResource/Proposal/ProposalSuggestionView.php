<?php

declare(strict_types=1);

namespace App\ApiResource\Proposal;

use Symfony\Component\Uid\Uuid;

final readonly class ProposalSuggestionView
{
    public function __construct(
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public ?Uuid $timeSlotId = null,
        public ?Uuid $locationId = null,
        public ?string $locationFullName = null,
        /** Côté gestionnaire : la plage recoupe un créneau existant (PROP-07). */
        public ?bool $conflict = null,
    ) {
    }
}

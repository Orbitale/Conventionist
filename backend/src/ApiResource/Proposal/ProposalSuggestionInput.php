<?php

declare(strict_types=1);

namespace App\ApiResource\Proposal;

use Symfony\Component\Uid\Uuid;

/**
 * Un créneau proposable existant (`timeSlotId`) ou une plage libre (`startsAt`, `endsAt`,
 * emplacement souhaité facultatif).
 */
final readonly class ProposalSuggestionInput
{
    public function __construct(
        public ?Uuid $timeSlotId = null,
        public ?\DateTimeImmutable $startsAt = null,
        public ?\DateTimeImmutable $endsAt = null,
        public ?Uuid $locationId = null,
    ) {
    }
}

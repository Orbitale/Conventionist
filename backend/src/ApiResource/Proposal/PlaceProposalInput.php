<?php

declare(strict_types=1);

namespace App\ApiResource\Proposal;

use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Placer sur un créneau vide existant, ou créer le créneau puis y placer l'activité.
 */
final readonly class PlaceProposalInput
{
    public function __construct(
        #[Assert\Positive]
        public int $version,
        public ?Uuid $timeSlotId = null,
        #[Assert\Valid]
        public ?NewSlotInput $newSlot = null,
    ) {
    }
}

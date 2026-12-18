<?php

declare(strict_types=1);

namespace App\ApiResource\Schedule;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class CancelSessionInput
{
    public function __construct(
        #[Assert\Positive]
        public int $version,
        #[Assert\Length(max: 2000)]
        public ?string $reason = null,
        /** Supprimer le créneau au lieu de le laisser vide. */
        public bool $deleteSlot = false,
    ) {
    }
}

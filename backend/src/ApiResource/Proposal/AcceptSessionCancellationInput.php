<?php

declare(strict_types=1);

namespace App\ApiResource\Proposal;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class AcceptSessionCancellationInput
{
    public function __construct(
        public bool $deleteSlot = false,
        #[Assert\Length(max: 2000)]
        public ?string $message = null,
    ) {
    }
}

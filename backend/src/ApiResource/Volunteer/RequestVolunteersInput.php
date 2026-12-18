<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class RequestVolunteersInput
{
    public function __construct(
        #[Assert\Range(min: 1, max: 100)]
        public int $count,
        #[Assert\Length(max: 2000)]
        public ?string $instructions = null,
    ) {
    }
}

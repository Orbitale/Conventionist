<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class AddWishByLinkInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(min: 32, max: 128)]
        public string $token,
        #[Assert\Valid]
        public ShiftWishInput $wish,
    ) {
    }
}

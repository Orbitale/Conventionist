<?php

declare(strict_types=1);

namespace App\ApiResource\Venue;

use App\ApiResource\Common\Rules;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class UpdateVenueInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 120)]
        #[Assert\Regex(pattern: Rules::NAME_FORBIDDEN, match: false, message: 'name.forbidden')]
        public string $name,
        #[Assert\NotBlank]
        #[Assert\Length(max: 500)]
        public string $address,
        #[Assert\Positive]
        public int $version,
        #[Assert\Length(max: 120)]
        public ?string $city = null,
        #[Assert\Length(max: 2000)]
        public ?string $contactDetails = null,
        #[Assert\Length(max: 2000)]
        public ?string $accessInfo = null,
        #[Assert\Length(max: 2000)]
        public ?string $accessibilityInfo = null,
    ) {
    }
}

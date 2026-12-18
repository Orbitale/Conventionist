<?php

declare(strict_types=1);

namespace App\ApiResource\Venue;

use App\ApiResource\Common\Rules;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class UpdateLocationInput
{
    /**
     * @param list<EquipmentItemInput> $equipment
     */
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 120)]
        #[Assert\Regex(pattern: Rules::NAME_FORBIDDEN, match: false, message: 'name.forbidden')]
        public string $name,
        #[Assert\Positive]
        public int $version,
        #[Assert\Range(min: 0, max: 1000000)]
        public ?int $capacity = null,
        #[Assert\Length(max: 2000)]
        public ?string $accessibilityNotes = null,
        #[Assert\Valid]
        #[Assert\Count(max: 100)]
        public array $equipment = [],
    ) {
    }
}

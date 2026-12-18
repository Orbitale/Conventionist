<?php

declare(strict_types=1);

namespace App\ApiResource\Activity;

use App\ApiResource\Common\Rules;
use App\Entity\Enum\ActivityType;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class UpdateActivityInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 120)]
        #[Assert\Regex(pattern: Rules::NAME_FORBIDDEN, match: false, message: 'name.forbidden')]
        public string $name,
        public ActivityType $type,
        #[Assert\Positive]
        public int $version,
        #[Assert\Length(max: 10000)]
        public ?string $description = null,
        #[Assert\Range(min: 5, max: 1440)]
        public ?int $usualDurationMinutes = null,
        #[Assert\Range(min: 1, max: 100000)]
        public ?int $minParticipants = null,
        #[Assert\Range(min: 1, max: 100000)]
        #[Assert\GreaterThanOrEqual(propertyPath: 'minParticipants')]
        public ?int $maxParticipants = null,
        #[Assert\Length(max: 500)]
        public ?string $audience = null,
        #[Assert\Length(max: 2000)]
        public ?string $requiredEquipment = null,
        #[Assert\Length(max: 2000)]
        public ?string $specialNeeds = null,
    ) {
    }
}

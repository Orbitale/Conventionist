<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use App\ApiResource\Common\Rules;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class UpdateVolunteerPostInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 120)]
        #[Assert\Regex(pattern: Rules::NAME_FORBIDDEN, match: false, message: 'name.forbidden')]
        public string $name,
        #[Assert\Positive]
        public int $version,
        /** Un RE ne peut pas changer l'équipe d'un poste. */
        public ?Uuid $teamId = null,
        #[Assert\Length(max: 2000)]
        public ?string $publicDescription = null,
        #[Assert\Length(max: 2000)]
        public ?string $instructions = null,
        #[Assert\Length(max: 2000)]
        public ?string $desiredSkills = null,
        public ?Uuid $locationId = null,
        #[Assert\Length(max: 120)]
        public ?string $freeLocation = null,
        public bool $public = false,
    ) {
    }
}

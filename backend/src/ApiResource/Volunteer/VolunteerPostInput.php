<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use App\ApiResource\Common\Rules;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class VolunteerPostInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 120)]
        #[Assert\Regex(pattern: Rules::NAME_FORBIDDEN, match: false, message: 'name.forbidden')]
        public string $name,
        public ?Uuid $teamId = null,
        #[Assert\Length(max: 2000)]
        public ?string $publicDescription = null,
        #[Assert\Length(max: 2000)]
        public ?string $instructions = null,
        #[Assert\Length(max: 2000)]
        public ?string $desiredSkills = null,
        /** Emplacement actif du lieu de l'évènement, de n'importe quel niveau. */
        public ?Uuid $locationId = null,
        #[Assert\Length(max: 120)]
        public ?string $freeLocation = null,
        /** « Proposé au public » ; interne par défaut (BENO-R4). */
        public bool $public = false,
    ) {
    }
}

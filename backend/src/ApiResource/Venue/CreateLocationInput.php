<?php

declare(strict_types=1);

namespace App\ApiResource\Venue;

use App\ApiResource\Common\Rules;
use App\Entity\Enum\LocationType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class CreateLocationInput
{
    public function __construct(
        public LocationType $type,
        #[Assert\NotBlank]
        #[Assert\Length(max: 120)]
        #[Assert\Regex(pattern: Rules::NAME_FORBIDDEN, match: false, message: 'name.forbidden')]
        public string $name,
        /** Étage : aucun ; salle : un étage ; stand : une salle. */
        public ?Uuid $parentId = null,
    ) {
    }
}

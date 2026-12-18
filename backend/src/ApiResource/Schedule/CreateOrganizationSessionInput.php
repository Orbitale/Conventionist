<?php

declare(strict_types=1);

namespace App\ApiResource\Schedule;

use App\ApiResource\Common\Rules;
use App\Entity\Enum\ActivityType;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Création rapide d'une activité de l'organisation, placée sur le créneau (PROG-05).
 */
final readonly class CreateOrganizationSessionInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 120)]
        #[Assert\Regex(pattern: Rules::NAME_FORBIDDEN, match: false, message: 'name.forbidden')]
        public string $name,
        public ActivityType $type,
        #[Assert\Length(max: 10000)]
        public ?string $description = null,
        #[Assert\Length(max: 500)]
        public ?string $audience = null,
        #[Assert\Length(max: 120)]
        #[Assert\Regex(pattern: Rules::NAME_FORBIDDEN, match: false, message: 'name.forbidden')]
        public ?string $hostDisplayName = null,
        /** Invite un animateur (ROL-04) ; il devient animateur à l'acceptation. */
        #[Assert\Email]
        #[Assert\Length(max: 254)]
        public ?string $inviteHostEmail = null,
    ) {
    }
}

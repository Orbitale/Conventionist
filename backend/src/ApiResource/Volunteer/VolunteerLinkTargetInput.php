<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Jeton du lien de gestion et objet visé (souhait ou affectation de cette candidature).
 */
final readonly class VolunteerLinkTargetInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(min: 32, max: 128)]
        public string $token,
        public Uuid $targetId,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\ApiResource\Venue;

use App\ApiResource\Common\Rules;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class UpdateMapInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 120)]
        #[Assert\Regex(pattern: Rules::NAME_FORBIDDEN, match: false, message: 'name.forbidden')]
        public string $name,
        /** Remplacer l'image conserve les éléments (PLAN-13). */
        public Uuid $imageId,
        #[Assert\Positive]
        public int $version,
        public ?Uuid $subjectLocationId = null,
    ) {
    }
}

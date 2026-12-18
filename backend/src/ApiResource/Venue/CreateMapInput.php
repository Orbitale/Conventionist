<?php

declare(strict_types=1);

namespace App\ApiResource\Venue;

use App\ApiResource\Common\Rules;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class CreateMapInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 120)]
        #[Assert\Regex(pattern: Rules::NAME_FORBIDDEN, match: false, message: 'name.forbidden')]
        public string $name,
        /** Fichier envoyé par `uploadVenueFile` pour ce lieu (SEC-07). */
        public Uuid $imageId,
        public ?Uuid $subjectLocationId = null,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\ApiResource\Registration;

use App\ApiResource\Common\Rules;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Inscription sur place par l'animateur : dans la limite de la jauge, sans forçage.
 */
final readonly class AddAttendeeInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 120)]
        #[Assert\Regex(pattern: Rules::NAME_FORBIDDEN, match: false, message: 'name.forbidden')]
        public string $name,
        #[Assert\Range(min: 1, max: 1000)]
        public int $partySize = 1,
    ) {
    }
}

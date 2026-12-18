<?php

declare(strict_types=1);

namespace App\ApiResource\Registration;

use App\ApiResource\Common\Rules;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class AddRegistrationManuallyInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 120)]
        #[Assert\Regex(pattern: Rules::NAME_FORBIDDEN, match: false, message: 'name.forbidden')]
        public string $name,
        #[Assert\Range(min: 1, max: 1000)]
        public int $partySize = 1,
        /** Contact facultatif (texte) ; ne rattache rien à un compte (SEC-22). */
        #[Assert\Length(max: 254)]
        public ?string $contact = null,
        /** Confirmation explicite pour dépasser la jauge (INS-08). */
        public bool $overrideCapacity = false,
    ) {
    }
}

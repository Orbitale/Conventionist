<?php

declare(strict_types=1);

namespace App\ApiResource\Registration;

use App\ApiResource\Common\Rules;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class RecoverLinksInput
{
    public function __construct(
        /** Adresse à laquelle renvoyer les liens de gestion. */
        #[Assert\NotBlank]
        #[Assert\Email]
        #[Assert\Length(max: 254)]
        public string $email,
        #[Assert\Choice(choices: Rules::LOCALES)]
        public string $locale = 'fr',
        #[Assert\Length(max: 200)]
        public ?string $website = null,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\ApiResource\Registration;

use App\ApiResource\Common\Rules;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class RegisterToSessionInput
{
    /**
     * @param list<string> $companions
     */
    public function __construct(
        /** Nom de l'inscription. */
        #[Assert\NotBlank]
        #[Assert\Length(max: 120)]
        #[Assert\Regex(pattern: Rules::NAME_FORBIDDEN, match: false, message: 'name.forbidden')]
        public string $name,
        /** Nombre de personnes, de 1 à la taille maximale de groupe de la séance. */
        #[Assert\Range(min: 1, max: 1000)]
        public int $partySize = 1,
        #[Assert\Count(max: 999)]
        #[Assert\All([new Assert\Length(max: 120)])]
        public array $companions = [],
        /** Obligatoire sans session ; ignoré pour un compte connecté. */
        #[Assert\Email]
        #[Assert\Length(max: 254)]
        public ?string $email = null,
        /** Langue de la page, pour les e-mails à un destinataire sans compte. */
        #[Assert\Choice(choices: Rules::LOCALES)]
        public string $locale = 'fr',
        /** Pot de miel anti-robots : doit rester vide (SEC-09). */
        #[Assert\Length(max: 200)]
        public ?string $website = null,
    ) {
    }
}

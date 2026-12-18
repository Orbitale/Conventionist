<?php

declare(strict_types=1);

namespace App\ApiResource\Account\Input;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Vérification d'adresse (CPT-01) : le lien prouve l'adresse, le mot de passe choisi à l'inscription
 * prouve que cette inscription vient bien de la même personne (SEC-04).
 */
final class VerifyEmailInput
{
    #[Assert\NotBlank]
    #[Assert\Length(max: 200)]
    public string $token = '';

    /** Mot de passe choisi à l'inscription. */
    #[Assert\NotBlank]
    #[Assert\Length(max: 128)]
    public string $password = '';
}

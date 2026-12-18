<?php

declare(strict_types=1);

namespace App\ApiResource\Account\Input;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Jeton d'un lien reçu par e-mail : porté dans le fragment de l'URL, envoyé ici dans le corps (SEC-13).
 */
final class LinkTokenInput
{
    #[Assert\NotBlank]
    #[Assert\Length(max: 200)]
    public string $token = '';
}

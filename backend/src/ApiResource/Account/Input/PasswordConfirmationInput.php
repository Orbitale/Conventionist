<?php

declare(strict_types=1);

namespace App\ApiResource\Account\Input;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Ré-authentification (SEC-24) : mot de passe actuel, et code du second facteur s'il est actif.
 */
final class PasswordConfirmationInput
{
    #[Assert\NotBlank]
    #[Assert\Length(max: 128)]
    public string $password = '';

    #[Assert\Length(max: 20)]
    public ?string $totpCode = null;
}

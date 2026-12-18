<?php

declare(strict_types=1);

namespace App\ApiResource\Account\Input;

use Symfony\Component\Validator\Constraints as Assert;

final class LoginInput
{
    #[Assert\NotBlank]
    #[Assert\Length(max: 254)]
    public string $email = '';

    #[Assert\NotBlank]
    #[Assert\Length(max: 128)]
    public string $password = '';

    /** Code TOTP à 6 chiffres ou code de secours, si le second facteur est actif. */
    #[Assert\Length(max: 20)]
    public ?string $totpCode = null;
}

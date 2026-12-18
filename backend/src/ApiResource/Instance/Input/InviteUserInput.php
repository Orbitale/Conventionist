<?php

declare(strict_types=1);

namespace App\ApiResource\Instance\Input;

use App\Security\Validation\EmailAddress;
use App\Security\Validation\PlainName;
use Symfony\Component\Validator\Constraints as Assert;

final class InviteUserInput
{
    #[Assert\NotBlank]
    #[EmailAddress]
    public string $email = '';

    #[Assert\NotBlank]
    #[PlainName]
    public string $displayName = '';

    /** Rôle initial : `none` ou `admin` — jamais super-administrateur (INST-04). */
    #[Assert\Choice(choices: ['none', 'admin'])]
    public string $role = 'none';

    #[Assert\Length(max: 5)]
    public ?string $locale = null;
}

<?php

declare(strict_types=1);

namespace App\ApiResource\Account\Input;

use App\Security\Validation\EmailAddress;
use App\Security\Validation\PlainName;
use App\Security\Validation\StrongPassword;
use Symfony\Component\Validator\Constraints as Assert;

final class RegisterInput
{
    #[Assert\NotBlank]
    #[PlainName]
    public string $displayName = '';

    #[Assert\NotBlank]
    #[EmailAddress]
    public string $email = '';

    #[Assert\NotBlank]
    #[StrongPassword]
    public string $password = '';

    /** Langue de la page au moment de l'envoi (langue du compte). */
    public ?string $locale = null;

    /** Jeton d'une invitation à un rôle (ROL-04) : permet la création si elle est fermée au public. */
    public ?string $invitationToken = null;
}

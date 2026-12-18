<?php

declare(strict_types=1);

namespace App\ApiResource\Account\Input;

use App\Security\Validation\EmailAddress;
use Symfony\Component\Validator\Constraints as Assert;

final class NewEmailInput
{
    #[Assert\NotBlank]
    #[EmailAddress]
    public string $email = '';
}

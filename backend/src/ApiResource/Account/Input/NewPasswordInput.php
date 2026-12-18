<?php

declare(strict_types=1);

namespace App\ApiResource\Account\Input;

use App\Security\Validation\StrongPassword;
use Symfony\Component\Validator\Constraints as Assert;

final class NewPasswordInput
{
    #[Assert\NotBlank]
    #[StrongPassword]
    public string $password = '';
}

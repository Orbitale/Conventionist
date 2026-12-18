<?php

declare(strict_types=1);

namespace App\ApiResource\Account\Input;

use Symfony\Component\Validator\Constraints as Assert;

final class EmailInput
{
    #[Assert\NotBlank]
    #[Assert\Length(max: 254)]
    public string $email = '';
}

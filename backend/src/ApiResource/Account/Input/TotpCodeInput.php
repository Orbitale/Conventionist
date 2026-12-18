<?php

declare(strict_types=1);

namespace App\ApiResource\Account\Input;

use Symfony\Component\Validator\Constraints as Assert;

final class TotpCodeInput
{
    #[Assert\NotBlank]
    #[Assert\Regex('/^\d{6}$/')]
    public string $code = '';
}

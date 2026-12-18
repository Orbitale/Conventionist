<?php

declare(strict_types=1);

namespace App\ApiResource\Instance\Input;

use Symfony\Component\Validator\Constraints as Assert;

final class GlobalRoleInput
{
    /** `ROLE_ADMIN` ou `ROLE_SUPER_ADMIN` (ROL-05). */
    #[Assert\Choice(choices: ['ROLE_ADMIN', 'ROLE_SUPER_ADMIN'])]
    public string $role = '';
}

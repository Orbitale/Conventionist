<?php

declare(strict_types=1);

namespace App\Entity\Enum;

enum RegistrationOrigin: string
{
    case Public = 'public';
    case Manager = 'manager';
    case Host = 'host';
}

<?php

declare(strict_types=1);

namespace App\Entity\Enum;

enum SessionAccess: string
{
    case Free = 'free';
    case Registration = 'registration';
}

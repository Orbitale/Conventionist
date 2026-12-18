<?php

declare(strict_types=1);

namespace App\Entity\Enum;

enum AssignmentOrigin: string
{
    case Manager = 'manager';
    case SelfService = 'self_service';
}

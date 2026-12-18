<?php

declare(strict_types=1);

namespace App\Entity\Enum;

enum SessionStatus: string
{
    case Planned = 'planned';
    case Cancelled = 'cancelled';
}

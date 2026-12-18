<?php

declare(strict_types=1);

namespace App\Entity\Enum;

enum BadgeKind: string
{
    case Volunteer = 'volunteer';
    case Host = 'host';
    case Custom = 'custom';
}

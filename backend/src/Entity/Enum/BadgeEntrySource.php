<?php

declare(strict_types=1);

namespace App\Entity\Enum;

enum BadgeEntrySource: string
{
    case Automatic = 'automatic';
    case Manual = 'manual';
}

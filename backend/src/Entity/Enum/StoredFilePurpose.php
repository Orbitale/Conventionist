<?php

declare(strict_types=1);

namespace App\Entity\Enum;

enum StoredFilePurpose: string
{
    case MapBackground = 'map_background';
    case EventCover = 'event_cover';
    case BadgeLogo = 'badge_logo';
    case InstanceLogo = 'instance_logo';
}

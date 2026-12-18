<?php

declare(strict_types=1);

namespace App\Entity\Enum;

enum MapShape: string
{
    case Marker = 'marker';
    case Polygon = 'polygon';
}

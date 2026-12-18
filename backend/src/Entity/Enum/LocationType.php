<?php

declare(strict_types=1);

namespace App\Entity\Enum;

enum LocationType: string
{
    case Floor = 'floor';
    case Room = 'room';
    case Booth = 'booth';
}

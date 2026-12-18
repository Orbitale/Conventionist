<?php

declare(strict_types=1);

namespace App\Entity\Enum;

enum VolunteerOrigin: string
{
    case Public = 'public';
    case Manager = 'manager';
}

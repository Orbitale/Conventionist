<?php

declare(strict_types=1);

namespace App\Entity\Enum;

enum RequestStatus: string
{
    case Open = 'open';
    case Accepted = 'accepted';
    case Declined = 'declined';
}

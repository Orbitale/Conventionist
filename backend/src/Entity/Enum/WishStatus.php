<?php

declare(strict_types=1);

namespace App\Entity\Enum;

enum WishStatus: string
{
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Declined = 'declined';
    case Withdrawn = 'withdrawn';
}

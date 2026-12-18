<?php

declare(strict_types=1);

namespace App\Entity\Enum;

enum VolunteerStatus: string
{
    case PendingConfirmation = 'pending_confirmation';
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Declined = 'declined';
    case Withdrawn = 'withdrawn';
}

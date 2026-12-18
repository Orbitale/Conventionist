<?php

declare(strict_types=1);

namespace App\Entity\Enum;

enum RegistrationStatus: string
{
    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case Cancelled = 'cancelled';
    case CancelledByOrganizer = 'cancelled_by_organizer';
}

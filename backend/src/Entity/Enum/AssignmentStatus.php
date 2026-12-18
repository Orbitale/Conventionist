<?php

declare(strict_types=1);

namespace App\Entity\Enum;

enum AssignmentStatus: string
{
    case Assigned = 'assigned';
    case Present = 'present';
    case Done = 'done';
    case Absent = 'absent';
    case Resigned = 'resigned';
    case Removed = 'removed';
}

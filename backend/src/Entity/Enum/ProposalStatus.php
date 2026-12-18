<?php

declare(strict_types=1);

namespace App\Entity\Enum;

enum ProposalStatus: string
{
    case Submitted = 'submitted';
    case Shortlisted = 'shortlisted';
    case Placed = 'placed';
    case Declined = 'declined';
    case Withdrawn = 'withdrawn';
}

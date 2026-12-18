<?php

declare(strict_types=1);

namespace App\Entity\Enum;

enum DigestKind: string
{
    case NewProposal = 'new_proposal';
    case ProposalWithdrawn = 'proposal_withdrawn';
    case NewVolunteer = 'new_volunteer';
    case VolunteerResignation = 'volunteer_resignation';
    case CancellationRequest = 'cancellation_request';
    case VolunteerRequest = 'volunteer_request';
    case ActivityUpdate = 'activity_update';
}

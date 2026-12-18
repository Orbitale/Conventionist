<?php

declare(strict_types=1);

namespace App\Security\Voter\Volunteer;

use App\Entity\TeamLead;
use App\Entity\User;
use App\Security\Voter\ObjectVoter;
use App\State\Volunteer\VolunteerAccess;

/**
 * `TEAM_LEAD_REMOVE` : gestionnaire de l'évènement de l'équipe.
 *
 * @extends ObjectVoter<TeamLead>
 */
final class TeamLeadVoter extends ObjectVoter
{
    public const string REMOVE = 'TEAM_LEAD_REMOVE';

    public function __construct(private readonly VolunteerAccess $access)
    {
    }

    protected function attributes(): array
    {
        return [self::REMOVE];
    }

    protected function subjectClass(): string
    {
        return TeamLead::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        return null !== $user && $this->access->allowsWrite($subject->team->event) && $this->access->isManager($subject->team->event, $user);
    }

    protected function superAdminMayOverride(string $attribute, object $subject): bool
    {
        return $this->access->allowsWrite($subject->team->event);
    }
}

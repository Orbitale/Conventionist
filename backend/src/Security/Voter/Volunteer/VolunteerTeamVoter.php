<?php

declare(strict_types=1);

namespace App\Security\Voter\Volunteer;

use App\Entity\User;
use App\Entity\VolunteerTeam;
use App\Security\Voter\ObjectVoter;
use App\State\Volunteer\VolunteerAccess;

/**
 * `VOLUNTEER_TEAM_MANAGE` : gestionnaire de l'évènement de l'équipe.
 *
 * @extends ObjectVoter<VolunteerTeam>
 */
final class VolunteerTeamVoter extends ObjectVoter
{
    public const string MANAGE = 'VOLUNTEER_TEAM_MANAGE';

    public function __construct(private readonly VolunteerAccess $access)
    {
    }

    protected function attributes(): array
    {
        return [self::MANAGE];
    }

    protected function subjectClass(): string
    {
        return VolunteerTeam::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        return null !== $user && $this->access->allowsWrite($subject->event) && $this->access->isManager($subject->event, $user);
    }

    protected function superAdminMayOverride(string $attribute, object $subject): bool
    {
        return $this->access->allowsWrite($subject->event);
    }
}

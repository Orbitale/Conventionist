<?php

declare(strict_types=1);

namespace App\Security\Voter\Volunteer;

use App\Entity\User;
use App\Entity\VolunteerShift;
use App\Security\Voter\ObjectVoter;
use App\State\Volunteer\VolunteerAccess;

/**
 * `VOLUNTEER_SHIFT_MANAGE` : gestionnaire de l'évènement ; responsable de l'équipe du poste.
 *
 * @extends ObjectVoter<VolunteerShift>
 */
final class VolunteerShiftVoter extends ObjectVoter
{
    public const string MANAGE = 'VOLUNTEER_SHIFT_MANAGE';

    public function __construct(private readonly VolunteerAccess $access)
    {
    }

    protected function attributes(): array
    {
        return [self::MANAGE];
    }

    protected function subjectClass(): string
    {
        return VolunteerShift::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        return null !== $user && $this->access->operatesPost($subject->post, $user);
    }

    protected function superAdminMayOverride(string $attribute, object $subject): bool
    {
        return $this->access->allowsWrite($subject->event);
    }
}

<?php

declare(strict_types=1);

namespace App\Security\Voter\Volunteer;

use App\Entity\User;
use App\Entity\VolunteerRequest;
use App\Security\Voter\ObjectVoter;
use App\State\Volunteer\VolunteerAccess;

/**
 * `VOLUNTEER_REQUEST_DECIDE` : gestionnaire de l'évènement de la séance (BENO-11).
 *
 * @extends ObjectVoter<VolunteerRequest>
 */
final class VolunteerRequestVoter extends ObjectVoter
{
    public const string DECIDE = 'VOLUNTEER_REQUEST_DECIDE';

    public function __construct(private readonly VolunteerAccess $access)
    {
    }

    protected function attributes(): array
    {
        return [self::DECIDE];
    }

    protected function subjectClass(): string
    {
        return VolunteerRequest::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        return null !== $user && $this->access->allowsWrite($subject->session->event) && $this->access->isManager($subject->session->event, $user);
    }

    protected function superAdminMayOverride(string $attribute, object $subject): bool
    {
        return $this->access->allowsWrite($subject->session->event);
    }
}

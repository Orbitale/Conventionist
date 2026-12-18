<?php

declare(strict_types=1);

namespace App\Security\Voter\Volunteer;

use App\Entity\User;
use App\Entity\Volunteer;
use App\Security\Voter\ObjectVoter;
use App\State\Volunteer\VolunteerAccess;

/**
 * `VOLUNTEER_MANAGE` : gestionnaire de l'évènement de la candidature.
 * `VOLUNTEER_CONTACT_READ` : gestionnaire ; responsable d'équipe dans les cas de BENO-09.
 * `VOLUNTEER_OWN` : titulaire de la candidature, et lui seul (Q-b01 : pas le super-administrateur),
 * quel que soit l'état de l'évènement (SEC-25).
 *
 * @extends ObjectVoter<Volunteer>
 */
final class VolunteerVoter extends ObjectVoter
{
    public const string MANAGE = 'VOLUNTEER_MANAGE';
    public const string CONTACT_READ = 'VOLUNTEER_CONTACT_READ';
    public const string OWN = 'VOLUNTEER_OWN';

    public function __construct(private readonly VolunteerAccess $access)
    {
    }

    protected function attributes(): array
    {
        return [self::MANAGE, self::CONTACT_READ, self::OWN];
    }

    protected function subjectClass(): string
    {
        return Volunteer::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        if (null === $user) {
            return false;
        }
        if (self::OWN === $attribute) {
            return true === $subject->user?->getId()->equals($user->getId());
        }
        if (!$this->access->allowsWrite($subject->event)) {
            return false;
        }

        return $this->access->isManager($subject->event, $user)
            || (self::CONTACT_READ === $attribute && [] !== $this->access->readableContacts([$subject], $this->access->ledTeams($subject->event, $user)));
    }

    protected function superAdminMayOverride(string $attribute, object $subject): bool
    {
        return self::OWN !== $attribute && $this->access->allowsWrite($subject->event);
    }
}

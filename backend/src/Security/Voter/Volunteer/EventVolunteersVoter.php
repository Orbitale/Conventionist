<?php

declare(strict_types=1);

namespace App\Security\Voter\Volunteer;

use App\Entity\Event;
use App\Entity\User;
use App\Security\Voter\ObjectVoter;
use App\State\Volunteer\VolunteerAccess;

/**
 * `EVENT_VOLUNTEERS_READ`, `VOLUNTEER_POST_CREATE` : gestionnaire de l'évènement, ou responsable
 * d'une de ses équipes (la collection est alors restreinte à son équipe ; le poste créé doit être
 * dans son équipe, vérifié par le provider). Évènement archivé : lecture des gestionnaires seuls.
 *
 * @extends ObjectVoter<Event>
 */
final class EventVolunteersVoter extends ObjectVoter
{
    public const string READ = 'EVENT_VOLUNTEERS_READ';
    public const string CREATE_POST = 'VOLUNTEER_POST_CREATE';

    public function __construct(private readonly VolunteerAccess $access)
    {
    }

    protected function attributes(): array
    {
        return [self::READ, self::CREATE_POST];
    }

    protected function subjectClass(): string
    {
        return Event::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        return null !== $user && $this->access->allowsWrite($subject)
            && ($this->access->isManager($subject, $user) || [] !== $this->access->ledTeams($subject, $user));
    }

    protected function superAdminMayOverride(string $attribute, object $subject): bool
    {
        return $this->access->allowsWrite($subject);
    }
}

<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\Activity;
use App\Entity\User;
use App\State\Event\EventAccess;

/**
 * `ORGANIZATION_ACTIVITY_MANAGE` (PROG-05) : gestionnaire de l'évènement propriétaire d'une
 * activité de l'organisation. Une activité d'animateur n'est jamais concernée, même pour un
 * super-administrateur. Sur un évènement archivé, aucune écriture (EVT-11).
 *
 * @extends ObjectVoter<Activity>
 */
final class OrganizationActivityVoter extends ObjectVoter
{
    public const string MANAGE = 'ORGANIZATION_ACTIVITY_MANAGE';

    public function __construct(private readonly EventAccess $access)
    {
    }

    protected function attributes(): array
    {
        return [self::MANAGE];
    }

    protected function subjectClass(): string
    {
        return Activity::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        $event = $subject->organizerEvent;

        return null !== $user && null !== $event && $this->access->allowsWrite($event) && $this->access->isManager($event, $user);
    }

    protected function superAdminMayOverride(string $attribute, object $subject): bool
    {
        return null !== $subject->organizerEvent && $this->access->allowsWrite($subject->organizerEvent);
    }
}

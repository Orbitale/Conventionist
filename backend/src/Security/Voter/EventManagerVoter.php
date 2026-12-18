<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Domain\Event\EventLifecycle;
use App\Entity\EventManager;
use App\Entity\User;
use App\State\Event\EventAccess;

/**
 * `EVENT_MANAGER_REMOVE` (EVT-08, ROL-04) : un gestionnaire de l'évènement retire une ligne de
 * gestionnaire. Refusé sur un évènement archivé (lecture seule). Ancienneté et dernier
 * gestionnaire sont des 409 du processor.
 *
 * @extends ObjectVoter<EventManager>
 */
final class EventManagerVoter extends ObjectVoter
{
    public const string REMOVE = 'EVENT_MANAGER_REMOVE';

    public function __construct(private readonly EventAccess $access)
    {
    }

    protected function attributes(): array
    {
        return [self::REMOVE];
    }

    protected function subjectClass(): string
    {
        return EventManager::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        return null !== $user && !EventLifecycle::isReadOnly($subject->event->status) && $this->access->isManager($subject->event, $user);
    }

    protected function superAdminMayOverride(string $attribute, object $subject): bool
    {
        return !EventLifecycle::isReadOnly($subject->event->status);
    }
}

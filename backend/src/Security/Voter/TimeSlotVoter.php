<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\TimeSlot;
use App\Entity\User;
use App\State\Event\EventAccess;

/**
 * `TIME_SLOT_MANAGE` : gestionnaire de l'évènement du créneau (chaîne créneau → évènement,
 * SEC-02). Sur un évènement archivé, aucune écriture (EVT-11).
 *
 * @extends ObjectVoter<TimeSlot>
 */
final class TimeSlotVoter extends ObjectVoter
{
    public const string MANAGE = 'TIME_SLOT_MANAGE';

    public function __construct(private readonly EventAccess $access)
    {
    }

    protected function attributes(): array
    {
        return [self::MANAGE];
    }

    protected function subjectClass(): string
    {
        return TimeSlot::class;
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

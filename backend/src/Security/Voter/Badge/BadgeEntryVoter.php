<?php

declare(strict_types=1);

namespace App\Security\Voter\Badge;

use App\Entity\BadgeEntry;
use App\Entity\User;
use App\Security\Voter\ObjectVoter;
use App\State\Event\EventAccess;

/**
 * `BADGE_ENTRY_MANAGE` : gestionnaire de l'évènement (chaîne entrée → type → évènement, SEC-02). Sur un
 * évènement archivé, seules les lectures passent (EVT-11).
 *
 * @extends ObjectVoter<BadgeEntry>
 */
final class BadgeEntryVoter extends ObjectVoter
{
    public const string MANAGE = 'BADGE_ENTRY_MANAGE';

    public function __construct(private readonly EventAccess $access)
    {
    }

    protected function attributes(): array
    {
        return [self::MANAGE];
    }

    protected function subjectClass(): string
    {
        return BadgeEntry::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        $event = $subject->badgeType->event;

        return null !== $user && $this->access->allowsWrite($event) && $this->access->isManager($event, $user);
    }

    protected function superAdminMayOverride(string $attribute, object $subject): bool
    {
        return $this->access->allowsWrite($subject->badgeType->event);
    }
}

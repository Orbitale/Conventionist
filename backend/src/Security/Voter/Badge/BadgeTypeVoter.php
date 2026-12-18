<?php

declare(strict_types=1);

namespace App\Security\Voter\Badge;

use App\Entity\BadgeType;
use App\Entity\User;
use App\Security\Voter\ObjectVoter;
use App\State\Event\EventAccess;

/**
 * `BADGE_TYPE_MANAGE` : gestionnaire de l'évènement (chaîne type → évènement, SEC-02). Sur un
 * évènement archivé, seules les lectures passent (EVT-11).
 *
 * @extends ObjectVoter<BadgeType>
 */
final class BadgeTypeVoter extends ObjectVoter
{
    public const string MANAGE = 'BADGE_TYPE_MANAGE';

    public function __construct(private readonly EventAccess $access)
    {
    }

    protected function attributes(): array
    {
        return [self::MANAGE];
    }

    protected function subjectClass(): string
    {
        return BadgeType::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        $event = $subject->event;

        return null !== $user && $this->access->allowsWrite($event) && $this->access->isManager($event, $user);
    }

    protected function superAdminMayOverride(string $attribute, object $subject): bool
    {
        return $this->access->allowsWrite($subject->event);
    }
}

<?php

declare(strict_types=1);

namespace App\Security\Voter\Activity;

use App\Entity\ActivityHost;
use App\Entity\User;
use App\Security\Voter\ObjectVoter;
use App\State\Activity\ActivityReader;

/**
 * `ACTIVITY_HOST_REMOVE` (PROP-03) : tout animateur de la même activité, y compris l'intéressé. Sur
 * une activité de l'organisation, l'animateur invité ne peut que se retirer lui-même. Le dernier
 * animateur est protégé par le processor (409 `last_host`).
 *
 * @extends ObjectVoter<ActivityHost>
 */
final class ActivityHostVoter extends ObjectVoter
{
    public const string REMOVE = 'ACTIVITY_HOST_REMOVE';

    public function __construct(private readonly ActivityReader $activities)
    {
    }

    protected function attributes(): array
    {
        return [self::REMOVE];
    }

    protected function subjectClass(): string
    {
        return ActivityHost::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        if (null === $user) {
            return false;
        }
        if ($subject->user->getId()->equals($user->getId())) {
            return true;
        }

        return null === $subject->activity->organizerEvent && $this->activities->isHost($subject->activity, $user);
    }

    protected function superAdminMayOverride(string $attribute, object $subject): bool
    {
        return false;
    }
}

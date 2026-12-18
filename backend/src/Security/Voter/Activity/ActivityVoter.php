<?php

declare(strict_types=1);

namespace App\Security\Voter\Activity;

use App\Entity\Activity;
use App\Entity\User;
use App\Security\Voter\ObjectVoter;
use App\State\Activity\ActivityReader;

/**
 * `ACTIVITY_HOST` (PROP-01 à PROP-03, PROP-12) : animateur de l'activité, invitation **acceptée**
 * (ligne `ActivityHost`). Une activité de l'organisation (PROG-05) appartient aux gestionnaires de
 * son évènement : l'animateur invité n'y a aucun droit d'écriture. Le super-administrateur n'agit
 * pas à la place d'un animateur (ROL-06, Q-b01).
 *
 * @extends ObjectVoter<Activity>
 */
final class ActivityVoter extends ObjectVoter
{
    public const string HOST = 'ACTIVITY_HOST';

    public function __construct(private readonly ActivityReader $activities)
    {
    }

    protected function attributes(): array
    {
        return [self::HOST];
    }

    protected function subjectClass(): string
    {
        return Activity::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        return null !== $user && null === $subject->organizerEvent && $this->activities->isHost($subject, $user);
    }

    protected function superAdminMayOverride(string $attribute, object $subject): bool
    {
        return false;
    }
}

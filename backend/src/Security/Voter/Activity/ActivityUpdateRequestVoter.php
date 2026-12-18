<?php

declare(strict_types=1);

namespace App\Security\Voter\Activity;

use App\Entity\ActivityUpdateRequest;
use App\Entity\User;
use App\Security\Voter\ObjectVoter;
use App\State\Event\EventAccess;

/**
 * `ACTIVITY_UPDATE_DECIDE` (PROP-14) : gestionnaire de l'évènement ; super-administrateur.
 * Sur un évènement archivé, plus aucune écriture (EVT-11).
 *
 * @extends ObjectVoter<ActivityUpdateRequest>
 */
final class ActivityUpdateRequestVoter extends ObjectVoter
{
    public const string DECIDE = 'ACTIVITY_UPDATE_DECIDE';

    public function __construct(private readonly EventAccess $access)
    {
    }

    protected function attributes(): array
    {
        return [self::DECIDE];
    }

    protected function subjectClass(): string
    {
        return ActivityUpdateRequest::class;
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

<?php

declare(strict_types=1);

namespace App\Security\Voter\Venue;

use App\Domain\Venue\Access\VenueAccess;
use App\Entity\User;
use App\Entity\VenueManager;
use App\Security\Voter\ObjectVoter;

/**
 * Retrait d'un gestionnaire (ROL-04) : GL du lieu. L'ancienneté et le dernier gestionnaire sont vérifiés par le processor.
 *
 * @extends ObjectVoter<VenueManager>
 */
final class VenueManagerVoter extends ObjectVoter
{
    public const string REMOVE = 'VENUE_MANAGER_REMOVE';

    public function __construct(private readonly VenueAccess $access)
    {
    }

    protected function attributes(): array
    {
        return [self::REMOVE];
    }

    protected function subjectClass(): string
    {
        return VenueManager::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        return null !== $user && $this->access->isManager($subject->venue, $user);
    }
}

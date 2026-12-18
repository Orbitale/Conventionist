<?php

declare(strict_types=1);

namespace App\Security\Voter\Venue;

use App\Domain\Venue\Access\VenueAccess;
use App\Entity\User;
use App\Entity\VenueAuthorizedOrganizer;
use App\Security\Voter\ObjectVoter;

/**
 * Retrait d'un organisateur autorisé (LIEU-11) : GL du lieu — jamais l'organisateur lui-même.
 *
 * @extends ObjectVoter<VenueAuthorizedOrganizer>
 */
final class VenueOrganizerVoter extends ObjectVoter
{
    public const string REMOVE = 'VENUE_ORGANIZER_REMOVE';

    public function __construct(private readonly VenueAccess $access)
    {
    }

    protected function attributes(): array
    {
        return [self::REMOVE];
    }

    protected function subjectClass(): string
    {
        return VenueAuthorizedOrganizer::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        return null !== $user && $this->access->isManager($subject->venue, $user);
    }
}

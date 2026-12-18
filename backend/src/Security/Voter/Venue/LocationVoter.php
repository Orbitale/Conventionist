<?php

declare(strict_types=1);

namespace App\Security\Voter\Venue;

use App\Domain\Venue\Access\VenueAccess;
use App\Entity\Location;
use App\Entity\User;
use App\Security\Voter\ObjectVoter;

/**
 * Emplacement → lieu (SEC-02) : GL du lieu de l'emplacement.
 *
 * @extends ObjectVoter<Location>
 */
final class LocationVoter extends ObjectVoter
{
    public const string MANAGE = 'LOCATION_MANAGE';

    public function __construct(private readonly VenueAccess $access)
    {
    }

    protected function attributes(): array
    {
        return [self::MANAGE];
    }

    protected function subjectClass(): string
    {
        return Location::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        return null !== $user && $this->access->isManager($subject->venue, $user);
    }
}

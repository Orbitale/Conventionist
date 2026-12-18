<?php

declare(strict_types=1);

namespace App\Security\Voter\Venue;

use App\Domain\Venue\Access\VenueAccess;
use App\Entity\MapElement;
use App\Entity\User;
use App\Security\Voter\ObjectVoter;

/**
 * Élément → plan → lieu (SEC-02) : GL du lieu du plan.
 *
 * @extends ObjectVoter<MapElement>
 */
final class MapElementVoter extends ObjectVoter
{
    public const string MANAGE = 'MAP_ELEMENT_MANAGE';

    public function __construct(private readonly VenueAccess $access)
    {
    }

    protected function attributes(): array
    {
        return [self::MANAGE];
    }

    protected function subjectClass(): string
    {
        return MapElement::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        return null !== $user && $this->access->isManager($subject->map->venue, $user);
    }
}

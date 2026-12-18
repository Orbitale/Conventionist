<?php

declare(strict_types=1);

namespace App\Security\Voter\Venue;

use App\Domain\Venue\Access\VenueAccess;
use App\Entity\User;
use App\Entity\VenueMap;
use App\Security\Voter\ObjectVoter;

/**
 * Plan → lieu (SEC-02) :
 *  - `MAP_MANAGE` : GL du lieu du plan ;
 *  - `MAP_READ` : GL du lieu ; si le plan est **publié**, aussi l'organisateur autorisé et le GE
 *    d'un évènement du lieu (SEC-21 : jamais les brouillons).
 *
 * @extends ObjectVoter<VenueMap>
 */
final class MapVoter extends ObjectVoter
{
    public const string MANAGE = 'MAP_MANAGE';
    public const string READ = 'MAP_READ';

    public function __construct(private readonly VenueAccess $access)
    {
    }

    protected function attributes(): array
    {
        return [self::MANAGE, self::READ];
    }

    protected function subjectClass(): string
    {
        return VenueMap::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        if (null === $user) {
            return false;
        }
        if ($this->access->isManager($subject->venue, $user)) {
            return true;
        }

        return self::READ === $attribute && $subject->published && $this->access->canRead($subject->venue, $user);
    }
}

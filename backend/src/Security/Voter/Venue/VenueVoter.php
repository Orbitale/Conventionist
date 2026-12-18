<?php

declare(strict_types=1);

namespace App\Security\Voter\Venue;

use App\Domain\Venue\Access\VenueAccess;
use App\Entity\User;
use App\Entity\Venue;
use App\Security\Voter\ObjectVoter;

/**
 * Droits sur un lieu (API-CONTRACT §2.2) :
 *  - `VENUE_MANAGE` : GL du lieu (SA par la classe de base) ;
 *  - `VENUE_DUPLICATE` : compte à la fois GL du lieu et AD (LIEU-08) ;
 *  - `VENUE_READ` : lecture bornée — GL, organisateur autorisé, GE d'un évènement du lieu (SEC-21).
 *
 * @extends ObjectVoter<Venue>
 */
final class VenueVoter extends ObjectVoter
{
    public const string MANAGE = 'VENUE_MANAGE';
    public const string DUPLICATE = 'VENUE_DUPLICATE';
    public const string READ = 'VENUE_READ';

    public function __construct(private readonly VenueAccess $access)
    {
    }

    protected function attributes(): array
    {
        return [self::MANAGE, self::DUPLICATE, self::READ];
    }

    protected function subjectClass(): string
    {
        return Venue::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        if (null === $user) {
            return false;
        }

        return match ($attribute) {
            self::MANAGE => $this->access->isManager($subject, $user),
            self::DUPLICATE => $user->hasRole(User::ROLE_ADMIN) && $this->access->isManager($subject, $user),
            default => $this->access->canRead($subject, $user),
        };
    }
}

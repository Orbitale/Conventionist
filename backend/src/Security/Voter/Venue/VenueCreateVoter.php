<?php

declare(strict_types=1);

namespace App\Security\Voter\Venue;

use App\Entity\User;
use App\Security\Voter\SuperAdminOverride;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * `VENUE_CREATE` (LIEU-02) : administrateur (AD), ou super-administrateur avec second facteur actif.
 * Attribut sans sujet : un refus répond 403. Un super-administrateur sans second facteur n'est pas
 * traité comme un administrateur (SEC-26).
 *
 * @extends Voter<string, mixed>
 */
final class VenueCreateVoter extends Voter
{
    public const string CREATE = 'VENUE_CREATE';

    public function __construct(private readonly SuperAdminOverride $superAdmin)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::CREATE === $attribute;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User || !$user->isActive()) {
            return false;
        }

        return $user->hasRole(User::ROLE_ADMIN) || $this->superAdmin->applies($user);
    }
}

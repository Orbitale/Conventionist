<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\User;
use App\Entity\Venue;
use App\Security\Http\Deny;
use App\State\Event\EventAccess;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Uid\Uuid;

/**
 * `EVENT_CREATE` (EVT-02, ROL-03) : administrateur, ou super-administrateur avec second facteur
 * actif — sinon 403.
 *
 * ROL-03, SEC-02 : le lieu désigné dans le corps (`venueId`) est autorisé ici, **avant** toute
 * validation de la charge : l'auteur doit en être gestionnaire ou organisateur autorisé (ou
 * super-administrateur), sinon le lieu « n'existe pas » et l'opération répond 404. Un identifiant
 * absent ou mal formé est laissé à la validation (le processor revérifie le lieu).
 *
 * @extends Voter<string, mixed>
 */
final class EventCreateVoter extends Voter
{
    public const string CREATE = 'EVENT_CREATE';

    public function __construct(
        private readonly SuperAdminOverride $superAdmin,
        private readonly EventAccess $access,
        private readonly EntityManagerInterface $em,
        private readonly RequestStack $requests,
    ) {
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
        if (!$user->hasRole(User::ROLE_ADMIN) && !$this->superAdmin->applies($user)) {
            return false;
        }

        $request = $this->requests->getMainRequest();
        if (null === $request) {
            return true;
        }
        $body = json_decode($request->getContent(), true);
        $venueId = \is_array($body) ? ($body['venueId'] ?? null) : null;
        if (!\is_string($venueId) || !Uuid::isValid($venueId)) {
            return true;
        }
        $venue = $this->em->find(Venue::class, Uuid::fromString($venueId));
        if (null === $venue || !$this->access->canOrganizeAt($venue, $user)) {
            $request->attributes->set(Deny::SUBJECT_MISSING, true);

            return false;
        }

        return true;
    }
}

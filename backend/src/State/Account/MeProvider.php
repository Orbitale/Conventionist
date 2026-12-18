<?php

declare(strict_types=1);

namespace App\State\Account;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Account\Totp\TotpManager;
use App\ApiResource\Account\Me;
use App\Entity\EventManager;
use App\Entity\TeamLead;
use App\Entity\User;
use App\Entity\VenueAuthorizedOrganizer;
use App\Entity\VenueManager;
use App\Security\Demo\DemoMode;
use App\Security\Session\CurrentSession;
use App\Security\Session\SessionPolicy;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * @implements ProviderInterface<Me>
 */
final readonly class MeProvider implements ProviderInterface
{
    public function __construct(private CurrentSession $current, private TotpManager $totp, private DemoMode $demo, private ClockInterface $clock, private EntityManagerInterface $em)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?Me
    {
        $user = $this->current->user();

        return null === $user ? null : $this->view($user);
    }

    public function view(User $user): Me
    {
        $totpEnabled = $this->totp->isEnabled($user);
        $session = $this->current->session();
        $recentAuthUntil = null;
        if (null !== $session && SessionPolicy::isRecentlyAuthenticated($session, $this->clock->now())) {
            $recentAuthUntil = $session->getReauthenticatedAt()?->modify('+'.SessionPolicy::RECENT_AUTH_SECONDS.' seconds');
        }

        return new Me(
            $user->getId()->toRfc4122(),
            $user->getEmail(),
            $user->getDisplayName(),
            $user->getLocale(),
            $user->getRoles(),
            $totpEnabled,
            $user->isSuperAdmin() && !$totpEnabled,
            $this->demo->locks($user),
            $recentAuthUntil,
            $user->getVersion(),
            $user->isSuperAdmin() && $totpEnabled,
            $user->hasRole(User::ROLE_ADMIN) || $user->isSuperAdmin(),
            $user->hasRole(User::ROLE_ADMIN) || $user->isSuperAdmin() || $this->has(VenueAuthorizedOrganizer::class, $user),
            $this->has(VenueManager::class, $user),
            $this->has(EventManager::class, $user),
            $this->has(TeamLead::class, $user),
        );
    }

    /**
     * Vrai si le compte a au moins une ligne de ce rôle contextuel (tables des domaines, lues
     * seulement : les droits eux-mêmes sont décidés par les voters de chaque domaine).
     *
     * @param class-string $roleEntity
     */
    private function has(string $roleEntity, User $user): bool
    {
        return null !== $this->em->createQueryBuilder()->select('1')->from($roleEntity, 'r')
            ->where('r.user = :user')->setParameter('user', $user)->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();
    }
}

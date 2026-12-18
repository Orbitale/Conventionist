<?php

declare(strict_types=1);

namespace App\Account\Role;

use App\Account\Instance\InstanceSettingsStore;
use App\Account\Totp\TotpManager;
use App\Account\UserDirectory;
use App\Entity\User;
use App\Security\Audit\AuditLogger;
use App\Security\Http\ApiProblemException;
use App\Security\Session\SessionManager;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Rôles globaux (ROL-05) : seul un super-administrateur donne ou retire `ROLE_ADMIN` et
 * `ROLE_SUPER_ADMIN` ; `ROLE_SUPER_ADMIN` ne se donne qu'à un compte vérifié, actif, au second
 * facteur actif ; le dernier super-administrateur actif ne peut être ni rétrogradé ni désactivé ;
 * personne ne modifie ses propres rôles.
 *
 * Toute modification se fait sous le verrou d'instance, l'acteur et la cible étant **relus en
 * base** : l'invariant tient sous concurrence (SEC-14).
 */
final readonly class GlobalRoleManager
{
    public function __construct(
        private InstanceSettingsStore $settings,
        private UserDirectory $users,
        private TotpManager $totp,
        private SessionManager $sessions,
        private AuditLogger $audit,
        private EntityManagerInterface $em,
    ) {
    }

    public function grant(User $actor, User $target, string $role): void
    {
        $this->settings->synchronized(function () use ($actor, $target, $role): void {
            $this->refreshAndCheckActor($actor, $target);
            self::assertStoredRole($role);

            if (User::ROLE_SUPER_ADMIN === $role) {
                $this->totp->reset();
                if (!$target->isActive() || !$this->totp->isEnabled($target)) {
                    throw ApiProblemException::conflict('super_admin_requirements', 'Le compte doit être vérifié, actif et avoir un second facteur actif.');
                }
            }
            if ($target->hasRole($role)) {
                return;
            }

            $target->grantRole($role);
            $this->em->flush();
            $this->audit->log('account.role_granted', $target, ['role' => $role], actor: $actor);
        });
    }

    public function revoke(User $actor, User $target, string $role): void
    {
        $this->settings->synchronized(function () use ($actor, $target, $role): void {
            $this->refreshAndCheckActor($actor, $target);
            self::assertStoredRole($role);
            if (!$target->hasRole($role)) {
                return;
            }
            if (User::ROLE_SUPER_ADMIN === $role) {
                $this->assertNotLastSuperAdmin($target);
            }

            $target->revokeRole($role);
            $this->em->flush();
            $this->audit->log('account.role_revoked', $target, ['role' => $role], actor: $actor);
        });
    }

    /**
     * Désactivation (ROL-07) : sessions révoquées, droits contextuels conservés mais inopérants.
     */
    public function disable(User $actor, User $target, \DateTimeImmutable $now): void
    {
        $this->settings->synchronized(function () use ($actor, $target, $now): void {
            $this->refreshAndCheckActor($actor, $target);
            if ($target->isDisabled()) {
                return;
            }
            if ($target->isSuperAdmin()) {
                $this->assertNotLastSuperAdmin($target);
            }

            $target->disable($now);
            $this->em->flush();
            $this->sessions->revokeAll($target);
            $this->audit->log('account.disabled', $target, actor: $actor);
        });
    }

    /**
     * Sous verrou : l'acteur doit encore être un super-administrateur actif, et ne pas être la cible.
     */
    private function refreshAndCheckActor(User $actor, User $target): void
    {
        $this->em->refresh($actor);
        $this->em->refresh($target);

        if ($actor->getId()->equals($target->getId())) {
            throw ApiProblemException::conflict('own_account', 'Personne ne modifie ses propres rôles ni ne désactive son propre compte.');
        }
        if (!$actor->isActive() || !$actor->isSuperAdmin()) {
            throw ApiProblemException::forbidden('access_denied', 'Accès refusé.');
        }
        if ($target->isDeleted()) {
            throw new ApiProblemException(404, 'not_found', 'Compte introuvable.');
        }
    }

    private function assertNotLastSuperAdmin(User $target): void
    {
        $others = array_filter($this->users->activeSuperAdmins(), static fn (User $admin): bool => !$admin->getId()->equals($target->getId()));
        if ($target->isActive() && [] === $others) {
            throw ApiProblemException::conflict('last_super_admin', 'Le dernier super-administrateur actif ne peut être ni rétrogradé ni désactivé.');
        }
    }

    private static function assertStoredRole(string $role): void
    {
        if (!\in_array($role, User::STORED_ROLES, true)) {
            throw new \InvalidArgumentException(\sprintf('Rôle global inconnu : %s', $role));
        }
    }
}

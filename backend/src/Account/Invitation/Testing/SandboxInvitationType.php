<?php

declare(strict_types=1);

namespace App\Account\Invitation\Testing;

use App\Account\Invitation\InvitationType;
use App\Entity\Invitation;
use App\Entity\User;
use App\Security\Http\ApiProblemException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\Uid\Uuid;

/**
 * Type d'invitation **des tests seulement** (environnement `test`) : il éprouve le mécanisme
 * commun sans dépendre d'un domaine, et sert d'exemple minimal aux chantiers de domaine. L'objet
 * cible est un compte (« l'atelier » de ce compte) ; son propriétaire peut y inviter.
 *
 * @implements InvitationType<User>
 */
#[When(env: 'test')]
final class SandboxInvitationType implements InvitationType
{
    public const string CODE = 'test_sandbox';

    /** @var list<array{string, string}> couples (identifiant de l'atelier, identifiant du compte ajouté) */
    public static array $granted = [];
    public static bool $full = false;

    /**
     * @return list<array{string, string}>
     */
    public static function granted(): array
    {
        return self::$granted;
    }

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function code(): string
    {
        return self::CODE;
    }

    public function manageAttribute(): string
    {
        return SandboxVoter::MANAGE;
    }

    public function requiresRecentAuth(): bool
    {
        return true;
    }

    public function findTarget(Uuid $id): ?object
    {
        $user = $this->em->find(User::class, $id);

        return null === $user || $user->isDeleted() ? null : $user;
    }

    public function targetId(object $target): Uuid
    {
        return $target->getId();
    }

    public function targetLabel(object $target): string
    {
        return 'Atelier de test';
    }

    public function authority(object $target): object
    {
        return $target;
    }

    public function lockForAcceptance(object $target): void
    {
    }

    public function grant(object $target, User $user, Invitation $invitation): void
    {
        if (self::$full) {
            throw ApiProblemException::conflict('limit_reached', 'Plafond atteint.');
        }
        self::$granted[] = [$target->getId()->toRfc4122(), $user->getId()->toRfc4122()];
    }

    public function notifiedOnAcceptance(object $target): iterable
    {
        return [$target];
    }

    public function auditScope(object $target): ?object
    {
        return null;
    }

    public static function resetState(): void
    {
        self::$granted = [];
        self::$full = false;
    }
}

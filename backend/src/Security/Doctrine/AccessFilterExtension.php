<?php

declare(strict_types=1);

namespace App\Security\Doctrine;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Extension\QueryItemExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use App\Entity\User;
use App\Security\Session\CurrentSession;
use App\Security\Voter\SuperAdminOverride;
use Doctrine\ORM\QueryBuilder;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Classe de base des extensions de requête de domaine (SEC-03) : toute collection est restreinte
 * **à la source** selon l'utilisateur, jamais par un filtre fourni par le client. La même
 * contrainte s'applique à la lecture d'un élément : un objet hors périmètre n'est pas trouvé (404).
 *
 *     final class EventAccessExtension extends AccessFilterExtension
 *     {
 *         protected function entityClass(): string { return Event::class; }
 *
 *         protected function restrict(QueryBuilder $qb, string $alias, ?User $user, Operation $operation): void
 *         {
 *             if (null === $user) { $qb->andWhere('1 = 0'); return; }
 *             $qb->andWhere(sprintf('EXISTS (SELECT 1 FROM %s m WHERE m.event = %s AND m.user = :access_user)', EventManager::class, $alias))
 *                ->setParameter('access_user', $user->getId(), 'uuid');
 *         }
 *     }
 *
 * `supportsOperation()` limite l'extension à certaines opérations (par défaut : toutes celles dont
 * `stateOptions.entityClass` — ou la classe de ressource — est `entityClass()`), par exemple pour
 * distinguer la lecture publique de la lecture « gestionnaire ».
 *
 * Le super-administrateur avec second facteur actif n'est pas restreint (ROL-06), sauf si
 * `superAdminSeesAll()` renvoie faux. `$user` vaut nul pour un anonyme ou un compte inactif.
 */
abstract class AccessFilterExtension implements QueryCollectionExtensionInterface, QueryItemExtensionInterface
{
    private CurrentSession $current;
    private SuperAdminOverride $superAdminOverride;

    #[Required]
    public function setAccessContext(CurrentSession $current, SuperAdminOverride $superAdminOverride): void
    {
        $this->current = $current;
        $this->superAdminOverride = $superAdminOverride;
    }

    /**
     * @return class-string entité Doctrine filtrée
     */
    abstract protected function entityClass(): string;

    abstract protected function restrict(QueryBuilder $queryBuilder, string $alias, ?User $user, Operation $operation): void;

    protected function supportsOperation(Operation $operation): bool
    {
        return true;
    }

    protected function superAdminSeesAll(Operation $operation): bool
    {
        return true;
    }

    /**
     * @param array<string, mixed> $context
     */
    final public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $this->apply($queryBuilder, $resourceClass, $operation);
    }

    /**
     * @param array<string, mixed> $identifiers
     * @param array<string, mixed> $context
     */
    final public function applyToItem(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, array $identifiers, ?Operation $operation = null, array $context = []): void
    {
        $this->apply($queryBuilder, $resourceClass, $operation);
    }

    private function apply(QueryBuilder $queryBuilder, string $resourceClass, ?Operation $operation): void
    {
        if (null === $operation || $resourceClass !== $this->entityClass() || !$this->supportsOperation($operation)) {
            return;
        }

        $user = $this->current->user();
        $user = null !== $user && $user->isActive() ? $user : null;
        if ($this->superAdminOverride->applies($user) && $this->superAdminSeesAll($operation)) {
            return;
        }

        $alias = $queryBuilder->getRootAliases()[0] ?? throw new \LogicException('Requête sans alias racine.');
        $this->restrict($queryBuilder, $alias, $user, $operation);
    }
}

<?php

declare(strict_types=1);

namespace App\State\Instance;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\Pagination;
use ApiPlatform\State\Pagination\TraversablePaginator;
use ApiPlatform\State\ProviderInterface;
use App\Account\Admin\AccountRelation;
use App\Account\Admin\UserAdministration;
use App\Account\UserDirectory;
use App\ApiResource\Instance\AdminUser;
use App\ApiResource\Instance\AdminUserDetail;
use App\ApiResource\Instance\AdminUserRelation;
use App\Entity\TotpCredential;
use App\Entity\User;
use App\Security\Session\SessionManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Les comptes supprimés (anonymisés) n'apparaissent pas.
 *
 * @implements ProviderInterface<AdminUser|AdminUserDetail>
 */
final readonly class AdminUserProvider implements ProviderInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private UserDirectory $users,
        private UserAdministration $administration,
        private SessionManager $sessions,
        private Pagination $pagination,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminUser>|AdminUserDetail|null
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator|AdminUserDetail|null
    {
        if (!$operation instanceof CollectionOperationInterface) {
            $id = $uriVariables['id'] ?? null;
            $user = \is_string($id) ? $this->users->find($id) : null;

            return null === $user || $user->isDeleted() ? null : $this->detail($user);
        }

        $request = $context['request'] ?? null;
        \assert($request instanceof Request);
        $qb = $this->em->createQueryBuilder()->from(User::class, 'u')->where('u.deletedAt IS NULL');

        $q = trim((string) $request->query->get('q', ''));
        if ('' !== $q) {
            $qb->andWhere('LOWER(u.email) LIKE :q OR LOWER(u.displayName) LIKE :q')
                ->setParameter('q', '%'.addcslashes(mb_strtolower($q), '%_\\').'%');
        }
        $role = $request->query->get('role');
        if ('none' === $role) {
            $qb->andWhere("u.roles IS NULL OR u.roles = ''");
        } elseif (\is_string($role) && \in_array($role, User::STORED_ROLES, true)) {
            $qb->andWhere('u.roles LIKE :role')->setParameter('role', '%'.$role.'%');
        }
        foreach (['verified' => 'u.verifiedAt', 'disabled' => 'u.disabledAt'] as $parameter => $field) {
            $value = $request->query->get($parameter);
            if (null !== $value && '' !== $value) {
                $qb->andWhere($field.(filter_var($value, \FILTER_VALIDATE_BOOL) ? ' IS NOT NULL' : ' IS NULL'));
            }
        }

        $total = (int) (clone $qb)->select('COUNT(u.id)')->getQuery()->getSingleScalarResult();
        $limit = $this->pagination->getLimit($operation, $context);
        $offset = $this->pagination->getOffset($operation, $context);
        /** @var list<User> $users */
        $users = $qb->select('u')->orderBy('u.displayName', 'ASC')->addOrderBy('u.id', 'ASC')
            ->setFirstResult($offset)->setMaxResults($limit)->getQuery()->getResult();

        $withTotp = $this->usersWithTotp($users);
        $views = array_map(static fn (User $u): AdminUser => new AdminUser(
            $u->getId()->toRfc4122(),
            $u->getEmail(),
            $u->getDisplayName(),
            $u->getStoredRoles(),
            $u->isVerified(),
            $u->isDisabled(),
            isset($withTotp[$u->getId()->toRfc4122()]),
            $u->getCreatedAt(),
            $u->getLastLoginAt(),
        ), $users);

        return new TraversablePaginator(new \ArrayIterator($views), $this->pagination->getPage($context), $limit, $total);
    }

    public function detail(User $user): AdminUserDetail
    {
        return new AdminUserDetail(
            $user->getId()->toRfc4122(),
            $user->getEmail(),
            $user->getDisplayName(),
            $user->getLocale(),
            $user->getStoredRoles(),
            $user->isVerified(),
            $user->isDisabled(),
            [] !== $this->usersWithTotp([$user]),
            \count($this->sessions->activeSessions($user)),
            $user->getCreatedAt(),
            $user->getLastLoginAt(),
            array_map(
                static fn (AccountRelation $r): AdminUserRelation => new AdminUserRelation($r->kind, $r->objectType, $r->objectId, $r->label),
                $this->administration->relationsOf($user),
            ),
        );
    }

    /**
     * @param list<User> $users
     *
     * @return array<string, true>
     */
    private function usersWithTotp(array $users): array
    {
        if ([] === $users) {
            return [];
        }
        /** @var list<TotpCredential> $credentials */
        $credentials = $this->em->createQueryBuilder()->select('t')->from(TotpCredential::class, 't')
            ->where('t.user IN (:users)')->andWhere('t.enabledAt IS NOT NULL')
            ->setParameter('users', $users)->getQuery()->getResult();
        $ids = [];
        foreach ($credentials as $credential) {
            $ids[$credential->getUser()->getId()->toRfc4122()] = true;
        }

        return $ids;
    }
}

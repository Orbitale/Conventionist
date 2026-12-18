<?php

declare(strict_types=1);

namespace App\Tests\Security;

use ApiPlatform\Doctrine\Orm\Util\QueryNameGenerator;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Operation;
use App\Entity\User;
use App\Entity\Venue;
use App\Entity\VenueManager;
use App\Security\Doctrine\AccessFilterExtension;
use App\Security\Session\CurrentSession;
use App\Security\Voter\SuperAdminOverride;
use App\Tests\Security\Tooling\ApiTestCase;
use App\Tests\Security\Tooling\Services;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * SEC-03 : la classe de base des extensions de requête restreint à la source, selon le compte.
 */
final class AccessFilterExtensionTest extends ApiTestCase
{
    private Venue $mine;

    protected function setUp(): void
    {
        parent::setUp();
        $now = new \DateTimeImmutable(self::NOW);
        $this->mine = new Venue('Lieu géré', '1 rue A', $now);
        $this->api->em()->persist($this->mine);
        $this->api->em()->persist(new Venue('Lieu d\'autrui', '2 rue B', $now));
        $this->api->em()->flush();
    }

    public function testACollectionIsRestrictedToWhatTheAccountMaySee(): void
    {
        $manager = $this->api->createUser('gl@example.test');
        $this->api->em()->persist(new VenueManager($this->mine, $manager, new \DateTimeImmutable(self::NOW)));
        $this->api->em()->flush();

        self::assertSame(['Lieu géré'], $this->visibleTo($manager));
        self::assertSame([], $this->visibleTo($this->api->createUser('autre@example.test')));
        self::assertSame([], $this->visibleTo(null));
    }

    /**
     * ROL-07 : un compte désactivé garde ses rattachements, mais ils sont inopérants.
     */
    public function testAnInactiveAccountSeesNothing(): void
    {
        $manager = $this->api->createUser('gl@example.test');
        $this->api->em()->persist(new VenueManager($this->mine, $manager, new \DateTimeImmutable(self::NOW)));
        $manager->disable(new \DateTimeImmutable(self::NOW));
        $this->api->em()->flush();

        self::assertSame([], $this->visibleTo($manager));
    }

    /**
     * ROL-06 / SEC-26 : le super-administrateur voit tout, mais seulement avec son second facteur.
     */
    public function testTheSuperAdminIsUnrestrictedOnlyWithTotp(): void
    {
        self::assertSame(["Lieu d'autrui", 'Lieu géré'], $this->visibleTo($this->api->createUser('sa@example.test', ['ROLE_SUPER_ADMIN'], totp: true)));
        self::assertSame([], $this->visibleTo($this->api->createUser('sa2@example.test', ['ROLE_SUPER_ADMIN'])));
    }

    public function testOtherEntitiesAreLeftAlone(): void
    {
        $qb = $this->api->em()->createQueryBuilder()->select('u')->from(User::class, 'u');
        $this->extension()->applyToCollection($qb, new QueryNameGenerator(), User::class, new GetCollection());

        self::assertNull($qb->getDQLPart('where'));
    }

    /**
     * @return list<string> noms des lieux visibles, triés
     */
    private function visibleTo(?User $user): array
    {
        $storage = Services::get(static::getContainer(), TokenStorageInterface::class, 'security.token_storage');
        $user = null === $user ? null : $this->api->reload($user);
        $storage->setToken(null === $user ? null : new UsernamePasswordToken($user, 'api', $user->getRoles()));

        $qb = $this->api->em()->createQueryBuilder()->select('v.name')->from(Venue::class, 'v')->orderBy('v.name');
        $this->extension()->applyToCollection($qb, new QueryNameGenerator(), Venue::class, new GetCollection());

        /** @var list<string> $names */
        $names = $qb->getQuery()->getSingleColumnResult();

        return $names;
    }

    private function extension(): AccessFilterExtension
    {
        $extension = new class extends AccessFilterExtension {
            protected function entityClass(): string
            {
                return Venue::class;
            }

            protected function restrict(QueryBuilder $queryBuilder, string $alias, ?User $user, Operation $operation): void
            {
                if (null === $user) {
                    $queryBuilder->andWhere('1 = 0');

                    return;
                }
                $queryBuilder
                    ->andWhere(\sprintf('EXISTS (SELECT 1 FROM %s access_m WHERE access_m.venue = %s AND access_m.user = :access_user)', VenueManager::class, $alias))
                    ->setParameter('access_user', $user->getId(), 'uuid');
            }
        };
        $extension->setAccessContext(
            Services::get(static::getContainer(), CurrentSession::class),
            Services::get(static::getContainer(), SuperAdminOverride::class),
        );

        return $extension;
    }
}

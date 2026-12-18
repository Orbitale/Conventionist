<?php

declare(strict_types=1);

namespace App\Account;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Lecture des comptes. Les adresses passées ici sont toujours sous forme canonique (SEC-23).
 */
final readonly class UserDirectory
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function find(Uuid|string $id): ?User
    {
        if (\is_string($id)) {
            if (!Uuid::isValid($id)) {
                return null;
            }
            $id = Uuid::fromString($id);
        }

        $user = $this->em->find(User::class, $id);

        return null === $user || $user->isDeleted() ? null : $user;
    }

    public function findByEmail(string $canonicalEmail): ?User
    {
        return $this->em->getRepository(User::class)->findOneBy(['email' => $canonicalEmail]);
    }

    /**
     * Libère une adresse retenue par un compte jamais vérifié : personne n'a prouvé qu'elle est à
     * lui, il ne doit pas gêner qui vient de la prouver (SEC-22). Un compte vérifié n'est pas touché.
     */
    public function releaseUnverified(string $canonicalEmail): void
    {
        $user = $this->findByEmail($canonicalEmail);
        if (null === $user || $user->isVerified()) {
            return;
        }
        $deleted = $this->em->createQuery('DELETE FROM '.User::class.' u WHERE u.id = :id AND u.verifiedAt IS NULL')->setParameter('id', $user->getId(), UuidType::NAME)->execute();
        if (1 === $deleted) {
            $this->em->detach($user);
        }
    }

    /**
     * Super-administrateurs actifs (vérifiés, non désactivés), lus en base à l'instant.
     *
     * @return list<User>
     */
    public function activeSuperAdmins(): array
    {
        /** @var list<User> $users */
        $users = $this->em->createQuery(
            'SELECT u FROM '.User::class.' u WHERE u.verifiedAt IS NOT NULL AND u.disabledAt IS NULL AND u.deletedAt IS NULL AND u.roles LIKE :role'
        )->setParameter('role', '%'.User::ROLE_SUPER_ADMIN.'%')->getResult();

        return $users;
    }
}

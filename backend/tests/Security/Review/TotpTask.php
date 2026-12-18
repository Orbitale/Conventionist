<?php

declare(strict_types=1);

namespace App\Tests\Security\Review;

use App\Account\Totp\TotpManager;
use App\Entity\User;
use App\Tests\Concurrency\ConcurrentTask;
use App\Tests\Security\Tooling\Services;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Container\ContainerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Vérification d'un code (`code`) du compte `user` par le service qu'appellent la connexion et la
 * ré-authentification, sans le hachage du mot de passe qui étale les requêtes dans le temps.
 */
final class TotpTask implements ConcurrentTask
{
    public function run(ContainerInterface $container, array $arguments): array
    {
        $user = Services::get($container, EntityManagerInterface::class)->find(User::class, Uuid::fromString((string) $arguments['user']));
        \assert(null !== $user);

        return Services::get($container, TotpManager::class)->verify($user, (string) $arguments['code']) ? ['accepted' => true] : ['refused' => 'invalid_code'];
    }
}

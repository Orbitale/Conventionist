<?php

declare(strict_types=1);

namespace App\Tests\Concurrency\Task;

use App\Account\Role\GlobalRoleManager;
use App\Entity\User;
use App\Tests\Concurrency\ConcurrentTask;
use App\Tests\Security\Tooling\Services;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Container\ContainerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Un super-administrateur (`actor`) retire le rôle à un autre (`action: revoke`) ou le désactive
 * (`action: disable`).
 */
final class SuperAdminTask implements ConcurrentTask
{
    public function run(ContainerInterface $container, array $arguments): array
    {
        $em = Services::get($container, EntityManagerInterface::class);
        $roles = Services::get($container, GlobalRoleManager::class);
        $clock = Services::get($container, ClockInterface::class);

        $actor = $em->find(User::class, Uuid::fromString((string) $arguments['actor']));
        $target = $em->find(User::class, Uuid::fromString((string) $arguments['target']));
        \assert(null !== $actor && null !== $target);

        if ('disable' === $arguments['action']) {
            $roles->disable($actor, $target, $clock->now());
        } else {
            $roles->revoke($actor, $target, User::ROLE_SUPER_ADMIN);
        }

        return ['done' => (string) $arguments['action']];
    }
}

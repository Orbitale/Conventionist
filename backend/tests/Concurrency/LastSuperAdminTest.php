<?php

declare(strict_types=1);

namespace App\Tests\Concurrency;

use App\Entity\User;
use App\Tests\Concurrency\Task\SuperAdminTask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * ROL-05 : il reste toujours un super-administrateur actif, même quand les deux derniers se
 * rétrogradent ou se désactivent l'un l'autre au même instant.
 */
#[Group('concurrency')]
#[Group('last-super-admin')]
final class LastSuperAdminTest extends ConcurrencyTestCase
{
    private const int ROUNDS = 5;

    #[DataProvider('actions')]
    public function testTwoSuperAdminsCannotRemoveEachOther(string $first, string $second): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $a = $this->superAdmin(\sprintf('a%d-%s-%s@example.test', $round, $first, $second));
            $b = $this->superAdmin(\sprintf('b%d-%s-%s@example.test', $round, $first, $second));

            $results = $this->race([
                [SuperAdminTask::class, ['actor' => $a, 'target' => $b, 'action' => $first]],
                [SuperAdminTask::class, ['actor' => $b, 'target' => $a, 'action' => $second]],
            ]);

            self::assertCount(1, self::succeeded($results), \sprintf('Tour %d : exactement une des deux opérations aboutit. %s', $round, json_encode($results)));
            // Le perdant n'est plus un super-administrateur actif quand il obtient le verrou.
            self::assertSame(['access_denied'], self::refusals($results), \sprintf('Tour %d', $round));
            self::assertSame(1, $this->activeSuperAdmins(), \sprintf('Tour %d : il reste un super-administrateur actif.', $round));

            $this->connection()->executeStatement('DELETE FROM audit_log');
            $this->connection()->executeStatement('DELETE FROM app_user');
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function actions(): iterable
    {
        yield 'deux rétrogradations' => ['revoke', 'revoke'];
        yield 'deux désactivations' => ['disable', 'disable'];
        yield 'rétrogradation et désactivation' => ['revoke', 'disable'];
    }

    /**
     * Trois super-administrateurs : le troisième retire les deux autres pendant que ceux-ci le
     * retirent — quel que soit l'ordre, il en reste au moins un.
     */
    public function testThreeWayRemovalAlwaysLeavesOne(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $a = $this->superAdmin("a$round@example.test");
            $b = $this->superAdmin("b$round@example.test");
            $c = $this->superAdmin("c$round@example.test");

            $results = $this->race([
                [SuperAdminTask::class, ['actor' => $a, 'target' => $b, 'action' => 'revoke']],
                [SuperAdminTask::class, ['actor' => $b, 'target' => $c, 'action' => 'disable']],
                [SuperAdminTask::class, ['actor' => $c, 'target' => $a, 'action' => 'revoke']],
            ]);

            self::assertGreaterThanOrEqual(1, \count(self::succeeded($results)));
            self::assertGreaterThanOrEqual(1, $this->activeSuperAdmins(), \sprintf('Tour %d : %s', $round, json_encode($results)));
            self::assertSame(3 - \count(self::succeeded($results)), $this->activeSuperAdmins());

            $this->connection()->executeStatement('DELETE FROM audit_log');
            $this->connection()->executeStatement('DELETE FROM app_user');
        }
    }

    private function superAdmin(string $email): string
    {
        $now = new \DateTimeImmutable();
        $user = new User($email, 'Super-administrateur', 'fr', $now);
        $user->setPassword('not-a-usable-hash');
        $user->markVerified($now);
        $user->grantRole(User::ROLE_SUPER_ADMIN);
        $this->em()->persist($user);
        $this->em()->flush();

        return $user->getId()->toRfc4122();
    }

    private function activeSuperAdmins(): int
    {
        return $this->scalar("SELECT COUNT(*) FROM app_user WHERE roles::text LIKE '%ROLE_SUPER_ADMIN%' AND disabled_at IS NULL AND deleted_at IS NULL");
    }
}

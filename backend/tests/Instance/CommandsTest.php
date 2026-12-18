<?php

declare(strict_types=1);

namespace App\Tests\Instance;

use App\Entity\User;
use App\Tests\Security\Tooling\ApiTestCase;
use App\Tests\Security\Tooling\ApiTester;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class CommandsTest extends ApiTestCase
{
    protected function tearDown(): void
    {
        putenv('SUPER_ADMIN_PASSWORD');
        parent::tearDown();
    }

    private function command(string $name): CommandTester
    {
        return new CommandTester(new Application($this->api->client->getKernel())->find($name));
    }

    /**
     * INST-01 : le premier super-administrateur se crée en ligne de commande, jamais par l'API.
     */
    public function testCreateSuperAdmin(): void
    {
        putenv('SUPER_ADMIN_PASSWORD='.ApiTester::PASSWORD);
        $tester = $this->command('app:create-super-admin');

        self::assertSame(0, $tester->execute(['email' => 'Chef@Example.test', 'display-name' => 'Chef']));
        $user = $this->api->em()->getRepository(User::class)->findOneBy(['email' => 'chef@example.test']);
        self::assertNotNull($user);
        self::assertTrue($user->isSuperAdmin());
        self::assertTrue($user->isVerified());
        self::assertStringNotContainsString(ApiTester::PASSWORD, $tester->getDisplay());

        // Il se connecte, mais doit activer son second facteur avant toute fonction d'instance.
        $this->api->anonymous()->post('/api/auth/login', ['email' => 'chef@example.test', 'password' => ApiTester::PASSWORD]);
        self::assertStatus(200, $this->api);
        $this->api->withToken($this->api->string('token'))->get('/api/instance/settings');
        self::assertStatus(403, $this->api);
        self::assertSame('totp_setup_required', $this->api->code());

        // Jamais d'élévation d'un compte existant par la commande.
        self::assertSame(1, $tester->execute(['email' => 'chef@example.test']));
    }

    public function testCreateSuperAdminRefusesAWeakPasswordAndAnInvalidAddress(): void
    {
        putenv('SUPER_ADMIN_PASSWORD=motdepasse');
        self::assertSame(1, $this->command('app:create-super-admin')->execute(['email' => 'chef@example.test']));
        putenv('SUPER_ADMIN_PASSWORD='.ApiTester::PASSWORD);
        self::assertSame(1, $this->command('app:create-super-admin')->execute(['email' => 'pas une adresse']));
        self::assertSame(0, $this->api->em()->getRepository(User::class)->count([]));
    }

    /**
     * Annexe A : les comptes jamais vérifiés et les jetons expirés sont purgés.
     */
    public function testMaintenancePurgesUnverifiedAccountsAndExpiredTokens(): void
    {
        $this->api->anonymous()->post('/api/auth/register', ['displayName' => 'Ana', 'email' => 'ana@example.test', 'password' => ApiTester::PASSWORD]);
        $kept = $this->api->createUser('garde@example.test');
        $this->api->openSession($kept);

        static::mockTime('+8 days');
        self::assertSame(0, $this->command('app:account:maintenance')->execute([]));

        self::assertSame(0, $this->api->em()->getRepository(User::class)->count(['email' => 'ana@example.test']));
        self::assertSame(1, $this->api->em()->getRepository(User::class)->count(['email' => 'garde@example.test']));
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM account_token'));
    }
}

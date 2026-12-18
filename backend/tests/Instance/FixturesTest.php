<?php

declare(strict_types=1);

namespace App\Tests\Instance;

use App\DataFixtures\DemoAccounts;
use App\DataFixtures\ReferenceDate;
use App\Entity\TotpCredential;
use App\Entity\User;
use App\Tests\Security\Tooling\ApiTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * Outillage des données d'exemple : date de référence et comptes de démonstration (DEMO-02).
 */
final class FixturesTest extends ApiTestCase
{
    protected function tearDown(): void
    {
        $_SERVER['APP_DEMO'] = $_ENV['APP_DEMO'] = '0';
        parent::tearDown();
    }

    private function load(string ...$options): ApplicationTester
    {
        $application = new Application($this->api->client->getKernel());
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'doctrine:fixtures:load', '--append' => true, '--no-interaction' => true] + array_fill_keys($options, true));

        return $tester;
    }

    public function testReferenceDateIsRelativeAndTimezoneAware(): void
    {
        $date = new ReferenceDate('2027-03-20');

        self::assertSame('2027-03-20 00:00:00', $date->get()->format('Y-m-d H:i:s'));
        // 14 h à Paris le 22 mars 2027 (heure d'hiver, UTC+1).
        self::assertSame('2027-03-22T13:00:00+00:00', $date->at('+2 days 14:00', 'Europe/Paris')->format(\DATE_ATOM));
        // 14 h à Paris le 29 mars 2027, après le passage à l'heure d'été (UTC+2).
        self::assertSame('2027-03-29T12:00:00+00:00', $date->at('+9 days 14:00', 'Europe/Paris')->format(\DATE_ATOM));

        self::assertSame(new \DateTimeImmutable('today', new \DateTimeZone('UTC'))->format('Y-m-d'), new ReferenceDate()->get()->format('Y-m-d'));

        $this->expectException(\InvalidArgumentException::class);
        new ReferenceDate('20/03/2027')->get();
    }

    public function testDemoAccountsAreLoadedOnePerRoleWithALocalSuperAdmin(): void
    {
        $tester = $this->load();
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        $users = $this->api->em()->getRepository(User::class);
        foreach (DemoAccounts::ACCOUNTS as $role => [$email, $name]) {
            $user = $users->findOneBy(['email' => $email]);
            self::assertNotNull($user, $role);
            self::assertTrue($user->isDemo());
            self::assertTrue($user->isVerified());
            self::assertSame($name, $user->getDisplayName());
            self::assertSame('AD' === $role ? ['ROLE_ADMIN'] : [], array_values(array_diff($user->getRoles(), ['ROLE_USER'])));
        }

        $admin = $users->findOneBy(['email' => DemoAccounts::LOCAL_SUPER_ADMIN]);
        self::assertNotNull($admin);
        self::assertTrue($admin->isSuperAdmin());
        self::assertFalse($admin->isDemo());
        self::assertNotNull($this->api->em()->getRepository(TotpCredential::class)->findOneBy(['user' => $admin]));

        // Les comptes chargés se connectent avec le mot de passe public.
        $this->api->anonymous()->post('/api/auth/login', ['email' => DemoAccounts::email('GL'), 'password' => DemoAccounts::PASSWORD]);
        self::assertStatus(200, $this->api);
    }

    public function testDatesFollowTheReferenceDate(): void
    {
        $application = new Application($this->api->client->getKernel());
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'doctrine:fixtures:load', '--append' => true, '--no-interaction' => true, '--reference-date' => '2027-06-30']);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        $user = $this->api->em()->getRepository(User::class)->findOneBy(['email' => DemoAccounts::email('PA')]);
        self::assertNotNull($user);
        self::assertSame('2027-04-01 10:00', $user->getCreatedAt()->format('Y-m-d H:i'));
    }

    /**
     * SEC-19 : en mode démonstration, aucun super-administrateur dans les données d'exemple.
     */
    public function testNoSuperAdminInDemoMode(): void
    {
        self::ensureKernelShutdown();
        $_SERVER['APP_DEMO'] = $_ENV['APP_DEMO'] = '1';
        $this->setUp();

        $tester = $this->load();
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        self::assertSame(0, $this->api->dbInt("SELECT COUNT(*) FROM app_user WHERE roles::text LIKE '%ROLE_SUPER_ADMIN%'"));
        self::assertNotNull($this->api->em()->getRepository(User::class)->findOneBy(['email' => DemoAccounts::email('AD')]));
    }
}

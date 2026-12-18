<?php

declare(strict_types=1);

namespace App\Tests\Instance;

use App\Account\Invitation\Testing\SandboxInvitationType;
use App\DataFixtures\DemoAccounts;
use App\Entity\User;
use App\Tests\Security\Tooling\ApiTestCase;
use App\Tests\Security\Tooling\ApiTester;
use Symfony\Component\Clock\Clock;

/**
 * SEC-19 / DEMO-02 à DEMO-04 : mode démonstration, activé par la seule variable d'environnement.
 */
final class DemoModeTest extends ApiTestCase
{
    protected function setUp(): void
    {
        $_SERVER['APP_DEMO'] = $_ENV['APP_DEMO'] = '1';
        parent::setUp();
        SandboxInvitationType::resetState();
    }

    protected function tearDown(): void
    {
        $_SERVER['APP_DEMO'] = $_ENV['APP_DEMO'] = '0';
        parent::tearDown();
    }

    public function testInstanceAnnouncesDemoAccountsButNeverASuperAdmin(): void
    {
        $this->api->anonymous()->get('/api/instance');
        $instance = $this->api->json();
        self::assertTrue($instance['demo']);
        self::assertFalse($instance['registrationOpen']);
        // DEMO-02 : la prochaine réinitialisation est à venir, dans les 24 heures.
        self::assertIsString($instance['demoResetAt']);
        $resetAt = new \DateTimeImmutable($instance['demoResetAt']);
        $now = Clock::get()->now();
        self::assertGreaterThan($now, $resetAt);
        self::assertLessThanOrEqual($now->modify('+1 day'), $resetAt);
        $accounts = $instance['demoAccounts'];
        self::assertIsArray($accounts);
        self::assertSame(array_keys(DemoAccounts::ACCOUNTS), array_column($accounts, 'role'));
        self::assertNotContains('SA', array_column($accounts, 'role'));
        self::assertNotContains(DemoAccounts::LOCAL_SUPER_ADMIN, array_column($accounts, 'email'));
    }

    public function testPublicAccountFunctionsAreDisabled(): void
    {
        $this->api->createUser('ana@demo.invalid');

        $this->api->anonymous()->post('/api/auth/register', ['displayName' => 'Ana', 'email' => 'nouvelle@demo.invalid', 'password' => ApiTester::PASSWORD]);
        self::assertStatus(403, $this->api);
        self::assertSame('demo_locked', $this->api->code());

        $this->api->post('/api/auth/forgot-password', ['email' => 'ana@demo.invalid']);
        self::assertStatus(403, $this->api);
        self::assertSame('demo_locked', $this->api->code());
        self::assertCount(0, $this->emails());
    }

    /**
     * DEMO-03 : un compte de démonstration ne change ni son e-mail, ni son mot de passe, ni son
     * second facteur, et ne se supprime pas.
     */
    public function testDemoAccountsAreLocked(): void
    {
        $demo = $this->api->createUser('benevole@demo.invalid', demo: true);
        $this->api->as($demo)->get('/api/me');
        self::assertTrue($this->api->json()['demoLocked']);

        $attempts = [
            ['POST', '/api/me/change-password', ['password' => 'Nouvelle-Phrase-Secrete-73']],
            ['POST', '/api/me/change-email', ['email' => 'autre@demo.invalid']],
            ['POST', '/api/me/delete', []],
            ['POST', '/api/me/totp/setup', []],
            ['POST', '/api/me/auth-sessions/revoke-others', []],
            ['PUT', '/api/me', ['displayName' => 'Autre', 'locale' => 'fr', 'version' => 1]],
        ];
        foreach ($attempts as [$method, $path, $payload]) {
            $this->api->request($method, $path, $payload);
            self::assertStatus(403, $this->api, $path);
            self::assertSame('demo_locked', $this->api->code(), $path);
        }

        $this->api->anonymous()->post('/api/auth/login', ['email' => 'benevole@demo.invalid', 'password' => ApiTester::PASSWORD]);
        self::assertStatus(200, $this->api);
    }

    /**
     * SEC-19 : aucun e-mail ne sort d'une instance de démonstration.
     */
    public function testNoEmailLeavesTheInstance(): void
    {
        $owner = $this->api->createUser('gestionnaire@demo.invalid', demo: true);

        $this->api->as($owner)->post('/api/invitations', ['type' => SandboxInvitationType::CODE, 'targetId' => $owner->getId()->toRfc4122(), 'email' => 'vraie.personne@example.org']);
        self::assertContains($this->api->client->getResponse()->getStatusCode(), [202, 422]);
        self::assertCount(0, $this->emails());
    }

    public function testInstanceSettingsAreReadOnly(): void
    {
        $admin = $this->api->createUser('sa@demo.invalid', [User::ROLE_SUPER_ADMIN], totp: true);

        $this->api->as($admin)->get('/api/instance/settings');
        self::assertStatus(200, $this->api);
        self::assertTrue($this->api->json()['readOnly']);

        $this->api->put('/api/instance/settings', [
            'name' => 'Piraté', 'contactEmail' => null, 'defaultLocale' => 'fr', 'legalNotice' => '', 'privacyPolicy' => '',
            'registrationOpen' => true, 'serviceWorkerEnabled' => true, 'version' => 1,
        ]);
        self::assertStatus(403, $this->api);
        self::assertSame('demo_locked', $this->api->code());
    }
}

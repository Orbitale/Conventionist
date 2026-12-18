<?php

declare(strict_types=1);

namespace App\Tests\Instance;

use App\Entity\User;
use App\Tests\Security\Tooling\ApiTestCase;
use App\Tests\Security\Tooling\ApiTester;

/**
 * INST-02 : réglages de l'instance.
 */
final class InstanceSettingsTest extends ApiTestCase
{
    private const array VALID = [
        'name' => 'Les Ludophiles',
        'contactEmail' => 'Contact@Example.test',
        'defaultLocale' => 'en',
        'legalNotice' => '<p>Association loi 1901</p>',
        'privacyPolicy' => '<p>Vos données restent ici.</p>',
        'registrationOpen' => false,
        'serviceWorkerEnabled' => false,
    ];

    private function admin(): User
    {
        return $this->api->createUser('sa@example.test', [User::ROLE_SUPER_ADMIN], totp: true);
    }

    public function testSuperAdminUpdatesSettingsAndThePublicDescriptionFollows(): void
    {
        $this->api->as($this->admin())->get('/api/instance/settings');
        self::assertStatus(200, $this->api);
        $version = $this->api->json()['version'];
        self::assertFalse($this->api->json()['readOnly']);

        $this->api->put('/api/instance/settings', self::VALID + ['version' => $version]);
        self::assertStatus(200, $this->api);
        self::assertSame('contact@example.test', $this->api->json()['contactEmail']);

        $this->api->anonymous()->get('/api/instance');
        $instance = $this->api->json();
        self::assertSame('Les Ludophiles', $instance['name']);
        self::assertSame(['en', 'fr'], $instance['locales']);
        self::assertFalse($instance['registrationOpen']);
        self::assertSame('off', $instance['serviceWorker']);

        $this->api->get('/api/instance/legal');
        self::assertStatus(200, $this->api);
        self::assertSame('<p>Association loi 1901</p>', $this->api->json()['legalNotice']);

        self::assertSame(1, $this->api->dbInt("SELECT COUNT(*) FROM audit_log WHERE action = 'instance.settings_updated'"));
    }

    /**
     * SEC-08 : le texte mis en forme est assaini à l'écriture.
     */
    public function testRichTextIsSanitized(): void
    {
        $this->api->as($this->admin())->get('/api/instance/settings');
        $payload = ['legalNotice' => '<p onclick="x()">Texte <script>alert(1)</script><a href="javascript:alert(1)">lien</a><img src=x onerror=alert(1)></p>'] + self::VALID;

        $this->api->put('/api/instance/settings', $payload + ['version' => $this->api->json()['version']]);
        self::assertStatus(200, $this->api);
        $html = $this->api->string('legalNotice');
        foreach (['<script', 'onclick', 'javascript:', 'onerror', '<img'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $html);
        }
        self::assertStringContainsString('Texte', $html);
    }

    public function testStaleVersionIsAConflict(): void
    {
        $this->api->as($this->admin())->get('/api/instance/settings');
        $version = $this->api->json()['version'];
        $this->api->put('/api/instance/settings', self::VALID + ['version' => $version]);
        self::assertStatus(200, $this->api);

        $this->api->put('/api/instance/settings', ['name' => 'Autre'] + self::VALID + ['version' => $version]);
        self::assertStatus(409, $this->api);
        self::assertSame('stale_object', $this->api->code());
        $this->api->anonymous()->get('/api/instance');
        self::assertSame('Les Ludophiles', $this->api->json()['name']);
    }

    public function testValidation(): void
    {
        $this->api->as($this->admin());

        $this->api->put('/api/instance/settings', ['defaultLocale' => 'de'] + self::VALID + ['version' => 1]);
        self::assertStatus(422, $this->api);
        $this->api->put('/api/instance/settings', ['name' => 'Voir https://evil.example'] + self::VALID + ['version' => 1]);
        self::assertStatus(422, $this->api);
        $this->api->put('/api/instance/settings', ['legalNotice' => str_repeat('a', 10001)] + self::VALID + ['version' => 1]);
        self::assertStatus(422, $this->api);
        $this->api->put('/api/instance/settings', self::VALID + ['version' => 1, 'demo' => true]);
        self::assertStatus(400, $this->api);
    }

    public function testSettingsAreReservedToSuperAdmins(): void
    {
        $this->api->anonymous()->get('/api/instance/settings');
        self::assertStatus(401, $this->api);

        $this->api->as($this->api->createUser('admin@example.test', [User::ROLE_ADMIN]))->get('/api/instance/settings');
        self::assertStatus(403, $this->api);
        $this->api->put('/api/instance/settings', self::VALID + ['version' => 1]);
        self::assertStatus(403, $this->api);

        $this->api->anonymous()->get('/api/instance');
        self::assertSame('Conventionist', $this->api->json()['name']);
    }

    /**
     * INST-02 : création de comptes fermée → l'inscription publique est refusée.
     */
    public function testClosedRegistrationRefusesPublicSignUp(): void
    {
        $this->api->as($this->admin())->get('/api/instance/settings');
        $this->api->put('/api/instance/settings', self::VALID + ['version' => $this->api->json()['version']]);

        $this->api->anonymous()->post('/api/auth/register', ['displayName' => 'Ana', 'email' => 'ana@example.test', 'password' => ApiTester::PASSWORD]);
        self::assertStatus(403, $this->api);
        self::assertSame('registration_closed', $this->api->code());
    }
}

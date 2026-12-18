<?php

declare(strict_types=1);

namespace App\Tests\Account;

use App\Entity\User;
use App\Tests\Security\Tooling\ApiTestCase;
use App\Tests\Security\Tooling\ApiTester;
use OTPHP\TOTP;

final class TotpTest extends ApiTestCase
{
    public function testSetupEnableThenLoginRequiresTheCode(): void
    {
        $user = $this->api->createUser('ana@example.test');

        $this->api->as($user)->post('/api/me/totp/setup');
        self::assertStatus(200, $this->api);
        $secret = $this->api->string('secret');
        self::assertNotSame('', $secret);
        self::assertStringStartsWith('otpauth://totp/', $this->api->string('uri'));

        // Tant que le code n'est pas confirmé, le second facteur n'est pas actif.
        $this->api->get('/api/me');
        self::assertFalse($this->api->json()['totpEnabled']);

        $this->api->post('/api/me/totp/enable', ['code' => '000000']);
        self::assertStatus(422, $this->api);
        self::assertSame('invalid_totp', $this->api->code());

        $totp = TOTP::createFromSecret($secret);
        $now = max(0, new \DateTimeImmutable(self::NOW, new \DateTimeZone('UTC'))->getTimestamp());
        $this->api->post('/api/me/totp/enable', ['code' => $totp->at($now)]);
        self::assertStatus(200, $this->api);
        $codes = array_map(strval(...), array_filter((array) $this->api->json()['recoveryCodes'], is_string(...)));
        self::assertCount(10, $codes);
        self::assertCount(10, array_unique($codes));

        // Le secret et les codes ne sont stockés ni en clair ni lisibles (SEC-11).
        $row = $this->api->em()->getConnection()->fetchAssociative('SELECT encrypted_secret, recovery_code_hashes FROM totp_credential');
        self::assertIsArray($row);
        self::assertStringNotContainsString($secret, json_encode($row, \JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString($codes[0], json_encode($row, \JSON_THROW_ON_ERROR));

        $this->api->anonymous()->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => ApiTester::PASSWORD]);
        self::assertStatus(401, $this->api);
        self::assertSame('totp_required', $this->api->code());

        $this->api->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => ApiTester::PASSWORD, 'totpCode' => '123456']);
        self::assertStatus(401, $this->api);
        self::assertSame('invalid_totp', $this->api->code());

        static::mockTime('+30 seconds');
        $this->api->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => ApiTester::PASSWORD, 'totpCode' => $totp->at($now + 30)]);
        self::assertStatus(200, $this->api);

        // Un code déjà utilisé n'est pas rejouable dans sa fenêtre.
        $this->api->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => ApiTester::PASSWORD, 'totpCode' => $totp->at($now + 30)]);
        self::assertStatus(401, $this->api);
        self::assertSame('invalid_totp', $this->api->code());
    }

    public function testRecoveryCodeWorksOnce(): void
    {
        $user = $this->api->createUser('ana@example.test');
        $this->api->as($user)->post('/api/me/totp/setup');
        $secret = $this->api->string('secret');
        self::assertNotSame('', $secret);
        $this->api->post('/api/me/totp/enable', ['code' => TOTP::createFromSecret($secret)->at(max(0, new \DateTimeImmutable(self::NOW)->getTimestamp()))]);
        $codes = array_map(strval(...), array_filter((array) $this->api->json()['recoveryCodes'], is_string(...)));
        $code = $codes[0];

        $this->api->anonymous()->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => ApiTester::PASSWORD, 'totpCode' => $code]);
        self::assertStatus(200, $this->api);

        $this->api->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => ApiTester::PASSWORD, 'totpCode' => $code]);
        self::assertStatus(401, $this->api);
    }

    /**
     * SEC-11 : le second facteur est obligatoire pour un super-administrateur. Sans lui, le rôle
     * n'ouvre aucune fonction d'instance, et il ne peut pas être désactivé.
     */
    public function testSuperAdminWithoutTotpCannotUseInstanceFunctions(): void
    {
        $admin = $this->api->createUser('sa@example.test', [User::ROLE_SUPER_ADMIN]);

        $this->api->as($admin)->get('/api/me');
        self::assertTrue($this->api->json()['totpSetupRequired']);

        $this->api->get('/api/instance/users');
        self::assertStatus(403, $this->api);
        self::assertSame('totp_setup_required', $this->api->code());
    }

    public function testSuperAdminCannotDisableTotp(): void
    {
        $admin = $this->api->createUser('sa@example.test', [User::ROLE_SUPER_ADMIN], totp: true);

        $this->api->as($admin)->get('/api/instance/users');
        self::assertStatus(200, $this->api);

        $this->api->post('/api/me/totp/disable');
        self::assertStatus(409, $this->api);
        self::assertSame('totp_required_for_role', $this->api->code());
    }

    public function testDisablingTotpNotifiesTheAccount(): void
    {
        $user = $this->api->createUser('ana@example.test', totp: true);

        $this->api->as($user)->post('/api/me/totp/disable');
        self::assertStatus(204, $this->api);

        $this->api->get('/api/me');
        self::assertFalse($this->api->json()['totpEnabled']);
        self::assertCount(1, $this->emails());
        self::assertStringContainsString('deux étapes désactivée', (string) $this->emails()[0]->getSubject());
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Tests\Security\Tooling\ApiTestCase;
use App\Tests\Security\Tooling\ApiTester;
use App\Tests\Security\Tooling\RateLimits;

/**
 * SEC-09 : limites atteintes puis rétablies, horloge fixée, valeurs de production.
 */
final class RateLimitTest extends ApiTestCase
{
    public function testLoginPerAccountAndAddressIsLimitedThenRestored(): void
    {
        RateLimits::enable(static::getContainer(), 'login_account_ip', 'login_ip');
        $this->api->createUser('ana@example.test');
        $this->api->anonymous();
        $limit = RateLimits::limit('login_account_ip');
        self::assertSame(5, $limit);

        for ($i = 0; $i < $limit; ++$i) {
            // Laisse passer le délai progressif par compte : seule la fenêtre de 15 min compte ici.
            static::mockTime('+31 seconds');
            $this->api->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => 'Mauvais-mot-de-passe-1']);
            self::assertStatus(401, $this->api, 'essai '.$i);
        }

        static::mockTime('+31 seconds');
        $response = $this->api->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => ApiTester::PASSWORD]);
        self::assertStatus(429, $this->api);
        self::assertSame('rate_limited', $this->api->code());
        self::assertGreaterThan(30, (int) $response->headers->get('Retry-After'));

        // Un autre compte, depuis la même adresse, n'est pas bloqué (limite par couple).
        $this->api->createUser('autre@example.test');
        $this->api->post('/api/auth/login', ['email' => 'autre@example.test', 'password' => ApiTester::PASSWORD]);
        self::assertStatus(200, $this->api);

        static::mockTime('+15 minutes');
        $this->api->anonymous()->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => ApiTester::PASSWORD]);
        self::assertStatus(200, $this->api);
    }

    public function testLoginPerAddressIsLimitedThenRestored(): void
    {
        RateLimits::enable(static::getContainer(), 'login_ip');
        $this->api->anonymous();
        $limit = RateLimits::limit('login_ip');
        self::assertSame(30, $limit);

        for ($i = 0; $i < $limit; ++$i) {
            $this->api->post('/api/auth/login', ['email' => 'inconnu'.$i.'@example.test', 'password' => 'Mauvais-mot-de-passe-1']);
            self::assertStatus(401, $this->api, 'essai '.$i);
        }
        $this->api->post('/api/auth/login', ['email' => 'encore@example.test', 'password' => 'Mauvais-mot-de-passe-1']);
        self::assertStatus(429, $this->api);

        // Une autre adresse cliente n'est pas concernée.
        $this->api->client->setServerParameter('REMOTE_ADDR', '203.0.113.9');
        $this->api->post('/api/auth/login', ['email' => 'encore@example.test', 'password' => 'Mauvais-mot-de-passe-1']);
        self::assertStatus(401, $this->api);
        $this->api->client->setServerParameter('REMOTE_ADDR', '127.0.0.1');

        static::mockTime('+1 hour +1 second');
        $this->api->post('/api/auth/login', ['email' => 'encore@example.test', 'password' => 'Mauvais-mot-de-passe-1']);
        self::assertStatus(401, $this->api);
    }

    public function testPublicFormsAreLimitedPerAddressThenRestored(): void
    {
        RateLimits::enable(static::getContainer(), 'public_form_ip');
        $this->api->anonymous();
        $limit = RateLimits::limit('public_form_ip');
        self::assertSame(10, $limit);

        for ($i = 0; $i < $limit; ++$i) {
            $this->api->post('/api/auth/forgot-password', ['email' => 'inconnu'.$i.'@example.test']);
            self::assertStatus(202, $this->api);
        }
        $response = $this->api->post('/api/auth/forgot-password', ['email' => 'ana@example.test']);
        self::assertStatus(429, $this->api);
        self::assertSame('rate_limited', $this->api->code());
        self::assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
        self::assertLessThanOrEqual(3600, (int) $response->headers->get('Retry-After'));

        static::mockTime('+1 hour +1 second');
        $this->api->post('/api/auth/forgot-password', ['email' => 'ana@example.test']);
        self::assertStatus(202, $this->api);
    }

    public function testInvalidLinkTokensAreLimitedPerAddress(): void
    {
        RateLimits::enable(static::getContainer(), 'invalid_link_token_ip');
        $this->api->createUser('ana@example.test', verified: false);
        $this->api->anonymous()->post('/api/auth/resend-verification', ['email' => 'ana@example.test']);
        $valid = $this->tokenMailedTo('ana@example.test', 'link/verify-email');

        for ($i = 0; $i < RateLimits::limit('invalid_link_token_ip'); ++$i) {
            $this->api->post('/api/auth/verify-email', ['token' => str_repeat('A', 42).\chr(65 + $i % 26), 'password' => ApiTester::PASSWORD]);
            self::assertStatus(400, $this->api);
        }

        // Même un jeton valide est refusé tant que la limite est atteinte : pas d'oracle.
        $this->api->post('/api/auth/verify-email', ['token' => $valid, 'password' => ApiTester::PASSWORD]);
        self::assertStatus(429, $this->api);

        static::mockTime('+1 hour +1 second');
        $this->api->post('/api/auth/verify-email', ['token' => $valid, 'password' => ApiTester::PASSWORD]);
        self::assertStatus(204, $this->api);
    }

    /**
     * SEC-29 : 3 e-mails par heure vers une même adresse non vérifiée ; la réponse reste identique.
     */
    public function testUnverifiedAddressReceivesAtMostThreeMailsPerHour(): void
    {
        RateLimits::enable(static::getContainer(), 'unverified_email_hourly', 'unverified_email_daily');
        $user = $this->api->createUser('ana@example.test');
        $this->api->as($user);

        for ($i = 0; $i < 5; ++$i) {
            $this->api->post('/api/me/change-email', ['email' => 'cible@example.test']);
            self::assertStatus(202, $this->api);
        }
        $toTarget = array_filter($this->emails(), static fn ($m): bool => 'cible@example.test' === $m->getTo()[0]->getAddress());
        self::assertCount(3, $toTarget);

        static::mockTime('+1 hour +1 second');
        $this->api->post('/api/auth/reauthenticate', ['password' => ApiTester::PASSWORD]);
        $this->api->post('/api/me/change-email', ['email' => 'cible@example.test']);
        self::assertStatus(202, $this->api);
        $toTarget = array_filter($this->emails(), static fn ($m): bool => 'cible@example.test' === $m->getTo()[0]->getAddress());
        self::assertCount(4, $toTarget);
    }

    /**
     * SEC-29 : plafond global de l'instance, avec alerte aux super-administrateurs.
     */
    public function testInstanceCapAlertsSuperAdmins(): void
    {
        RateLimits::enableWith(static::getContainer(), ['unverified_email_instance', 'manager_digest_event'], ['unverified_email_instance' => 2]);
        $this->api->createUser('sa@example.test', ['ROLE_SUPER_ADMIN'], totp: true);
        $user = $this->api->createUser('ana@example.test');
        $this->api->as($user);

        foreach (['a', 'b', 'c', 'd'] as $name) {
            $this->api->post('/api/me/change-email', ['email' => $name.'@example.test']);
            self::assertStatus(202, $this->api);
        }

        $recipients = array_map(static fn ($m): string => $m->getTo()[0]->getAddress(), $this->emails());
        self::assertContains('a@example.test', $recipients);
        self::assertContains('b@example.test', $recipients);
        self::assertNotContains('c@example.test', $recipients);
        self::assertNotContains('d@example.test', $recipients);
        // Une seule alerte par heure.
        self::assertCount(1, array_keys($recipients, 'sa@example.test', true));
    }

    public function testDataExportIsLimitedPerAccount(): void
    {
        RateLimits::enable(static::getContainer(), 'data_download_account');
        $user = $this->api->createUser('ana@example.test');
        $this->api->as($user);

        for ($i = 0; $i < RateLimits::limit('data_download_account'); ++$i) {
            $this->api->post('/api/me/data-export');
            self::assertStatus(200, $this->api);
        }
        $this->api->post('/api/me/data-export');
        self::assertStatus(429, $this->api);
    }
}

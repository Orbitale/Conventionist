<?php

declare(strict_types=1);

namespace App\Tests\Account;

use App\Account\Session\Transport;
use App\Entity\User;
use App\Tests\Security\Tooling\ApiTestCase;
use App\Tests\Security\Tooling\ApiTester;

final class SessionsTest extends ApiTestCase
{
    public function testListShowsOnlyMySessionsAndMarksTheCurrentOne(): void
    {
        $user = $this->api->createUser('ana@example.test');
        $other = $this->api->createUser('autre@example.test');
        $this->api->openSession($user, Transport::Web);
        $this->api->openSession($other);

        $this->api->as($user)->get('/api/me/auth-sessions');
        self::assertStatus(200, $this->api);
        $sessions = $this->api->json()['member'];
        self::assertIsArray($sessions);
        self::assertCount(2, $sessions);
        self::assertCount(1, array_filter($sessions, static fn (mixed $s): bool => \is_array($s) && true === $s['current']));
        foreach ($sessions as $session) {
            self::assertIsArray($session);
            $keys = array_values(array_filter(array_keys($session), static fn (string $k): bool => !str_starts_with($k, '@')));
            sort($keys);
            // Jamais le jeton ni son empreinte.
            self::assertSame(['createdAt', 'current', 'device', 'expiresAt', 'id', 'lastActiveAt', 'transport'], $keys);
        }
    }

    public function testRevokedTokenIsRefusedImmediately(): void
    {
        $user = $this->api->createUser('ana@example.test');
        $victim = $this->api->openSession($user);

        $this->api->as($user)->get('/api/me/auth-sessions');
        $target = array_values(array_filter($this->api->members(), static fn (array $s): bool => false === $s['current']))[0];
        self::assertIsString($target['id']);

        $this->api->delete('/api/me/auth-sessions/'.$target['id']);
        self::assertStatus(204, $this->api);

        $this->api->withToken($victim)->get('/api/me');
        self::assertStatus(401, $this->api);
        self::assertSame('session_invalid', $this->api->code());
    }

    public function testAnotherAccountsSessionIsNotFound(): void
    {
        $user = $this->api->createUser('ana@example.test');
        $other = $this->api->createUser('autre@example.test');
        $otherToken = $this->api->openSession($other);
        $otherId = $this->api->dbString('SELECT id FROM auth_session WHERE user_id = :u', ['u' => $other->getId()->toRfc4122()]);

        $this->api->as($user)->delete('/api/me/auth-sessions/'.$otherId);
        self::assertStatus(404, $this->api);

        $this->api->withToken($otherToken)->get('/api/me');
        self::assertStatus(200, $this->api);
    }

    public function testRevokeOthersKeepsTheCurrentSession(): void
    {
        $user = $this->api->createUser('ana@example.test');
        $other = $this->api->openSession($user);

        $this->api->as($user)->post('/api/me/auth-sessions/revoke-others');
        self::assertStatus(204, $this->api);
        $this->api->get('/api/me');
        self::assertStatus(200, $this->api);
        $this->api->withToken($other)->get('/api/me');
        self::assertStatus(401, $this->api);
    }

    /**
     * SEC-11 : un compte désactivé perd l'accès à la requête suivante, même avec un jeton antérieur.
     */
    public function testDisabledAccountLosesAccessWithAnEarlierToken(): void
    {
        $user = $this->api->createUser('ana@example.test');
        $this->api->as($user)->get('/api/me');
        self::assertStatus(200, $this->api);

        $this->api->em()->getConnection()->update('app_user', ['disabled_at' => self::NOW], ['id' => $user->getId()->toRfc4122()]);
        $this->api->em()->clear();

        $this->api->get('/api/me');
        self::assertStatus(401, $this->api);
        self::assertSame('session_invalid', $this->api->code());
    }

    /**
     * SEC-11 : les droits sont relus à chaque requête, jamais figés dans la session.
     */
    public function testRolesAreReadAgainOnEveryRequest(): void
    {
        $admin = $this->api->createUser('sa@example.test', [User::ROLE_SUPER_ADMIN], totp: true);
        $this->api->as($admin)->get('/api/instance/users');
        self::assertStatus(200, $this->api);

        $this->api->em()->getConnection()->update('app_user', ['roles' => null], ['id' => $admin->getId()->toRfc4122()]);
        $this->api->em()->clear();

        $this->api->get('/api/instance/users');
        self::assertStatus(403, $this->api);
    }

    /**
     * Annexe A : inactivité 30 j (site) et 60 j (application) ; durée absolue 90 j et 180 j.
     */
    public function testIdleAndAbsoluteLifetimes(): void
    {
        $user = $this->api->createUser('ana@example.test');
        $web = $this->api->openSession($user, Transport::Web);
        $app = $this->api->openSession($user, Transport::App);

        static::mockTime('+30 days -1 minute');
        $this->api->withToken($app)->get('/api/me');
        self::assertStatus(200, $this->api);
        static::mockTime('+2 minutes');
        // Le site n'a pas servi depuis 30 jours : expiré. L'application vient de servir.
        $this->api->withToken($web, Transport::Web)->get('/api/me');
        self::assertStatus(401, $this->api);
        $this->api->withToken($app)->get('/api/me');
        self::assertStatus(200, $this->api);

        // Utilisée régulièrement, l'application expire quand même au bout de 180 jours.
        for ($day = 50; $day <= 170; $day += 20) {
            static::mockTime('+20 days');
            $this->api->get('/api/me');
            self::assertStatus(200, $this->api, 'jour '.$day);
        }
        static::mockTime('+9 days');
        $this->api->get('/api/me');
        self::assertStatus(200, $this->api, 'jour 179');
        static::mockTime('+2 days');
        $this->api->get('/api/me');
        self::assertStatus(401, $this->api);
    }

    public function testSuperAdminSessionsAreShorter(): void
    {
        $admin = $this->api->createUser('sa@example.test', [User::ROLE_SUPER_ADMIN], totp: true);
        $this->api->as($admin);

        static::mockTime('+11 hours +59 minutes');
        $this->api->get('/api/me');
        self::assertStatus(200, $this->api);
        static::mockTime('+12 hours +1 minute');
        $this->api->get('/api/me');
        self::assertStatus(401, $this->api);
    }

    public function testTwentyActiveSessionsAtMost(): void
    {
        $user = $this->api->createUser('ana@example.test');
        $first = $this->api->openSession($user);
        for ($i = 0; $i < 19; ++$i) {
            static::mockTime('+1 second');
            $this->api->openSession($user);
        }

        static::mockTime('+1 second');
        $this->api->anonymous()->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => ApiTester::PASSWORD]);
        self::assertStatus(200, $this->api);

        $this->api->withToken($first)->get('/api/me');
        self::assertStatus(401, $this->api);
        self::assertSame(20, $this->api->dbInt('SELECT COUNT(*) FROM auth_session WHERE revoked_at IS NULL'));
    }

    public function testTokensAreStoredHashed(): void
    {
        $user = $this->api->createUser('ana@example.test');
        $this->api->anonymous()->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => ApiTester::PASSWORD]);
        $token = $this->api->string('token');

        $stored = $this->api->dbString('SELECT token_hash FROM auth_session WHERE user_id = :u', ['u' => $user->getId()->toRfc4122()]);
        self::assertNotSame($token, $stored);
        self::assertSame(hash('sha256', $token), $stored);
    }

    /**
     * Déconnexion faite hors ligne : le client n'a gardé que l'empreinte du jeton (SEC-15).
     */
    public function testSessionCanBeRevokedByItsTokenFingerprint(): void
    {
        $user = $this->api->createUser('ana@example.test');
        $token = $this->api->openSession($user);
        $other = $this->api->openSession($user);

        $known = $this->api->anonymous()->post('/api/auth/revoke-session', ['tokenHash' => hash('sha256', $token)]);
        $unknown = $this->api->post('/api/auth/revoke-session', ['tokenHash' => hash('sha256', 'inconnu')]);
        self::assertSame(204, $known->getStatusCode());
        self::assertSame($known->getStatusCode(), $unknown->getStatusCode());
        self::assertSame($known->getContent(), $unknown->getContent());

        $this->api->withToken($token)->get('/api/me');
        self::assertStatus(401, $this->api);
        $this->api->withToken($other)->get('/api/me');
        self::assertStatus(200, $this->api);

        // L'empreinte ne permet pas de s'authentifier, et le jeton lui-même n'est pas une empreinte.
        $this->api->withToken(hash('sha256', $other))->get('/api/me');
        self::assertStatus(401, $this->api);
        $this->api->anonymous()->post('/api/auth/revoke-session', ['tokenHash' => $other]);
        self::assertStatus(422, $this->api);
    }

    /**
     * Seule la connexion renvoie un jeton dans un corps de réponse, et seulement au client « app ».
     */
    public function testNoOtherOperationReturnsATokenInItsBody(): void
    {
        $user = $this->api->createUser('ana@example.test');
        $token = $this->api->as($user)->token();
        self::assertNotNull($token);

        foreach (['/api/me', '/api/me/auth-sessions', '/api/me/invitations'] as $path) {
            $this->api->get($path);
            self::assertStatus(200, $this->api);
            self::assertStringNotContainsString($token, (string) $this->api->client->getResponse()->getContent());
            self::assertStringNotContainsString(hash('sha256', $token), (string) $this->api->client->getResponse()->getContent());
        }
        $this->api->post('/api/auth/reauthenticate', ['password' => ApiTester::PASSWORD]);
        self::assertSame('', $this->api->client->getResponse()->getContent());
        $this->api->post('/api/me/data-export');
        self::assertStringNotContainsString($token, (string) $this->api->client->getResponse()->getContent());
    }
}

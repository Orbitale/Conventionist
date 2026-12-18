<?php

declare(strict_types=1);

namespace App\Tests\Account;

use App\Account\Session\Transport;
use App\Security\Session\SessionCookie;
use App\Tests\Security\Tooling\ApiTestCase;
use App\Tests\Security\Tooling\ApiTester;
use Symfony\Component\HttpFoundation\Cookie;

final class LoginTest extends ApiTestCase
{
    public function testAppLoginReturnsATokenAndNoCookie(): void
    {
        $user = $this->api->createUser('ana@example.test');

        $response = $this->api->anonymous()->post('/api/auth/login', ['email' => ' Ana@Example.TEST ', 'password' => ApiTester::PASSWORD]);

        self::assertStatus(200, $this->api);
        $body = $this->api->json();
        self::assertSame($user->getId()->toRfc4122(), $body['userId']);
        self::assertIsString($body['token']);
        self::assertSame([], $response->headers->getCookies());
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $this->api->withToken($body['token'])->get('/api/me');
        self::assertStatus(200, $this->api);
        self::assertSame('ana@example.test', $this->api->json()['ownEmail']);
    }

    /**
     * SEC-11 : le site reçoit un cookie `__Host-`, HttpOnly, Secure, SameSite=Lax, Path=/, sans
     * domaine — et jamais le jeton dans le corps.
     */
    public function testWebLoginSetsAHostCookieAndNoTokenInTheBody(): void
    {
        $this->api->createUser('ana@example.test');

        $response = $this->api->anonymous(Transport::Web)->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => ApiTester::PASSWORD]);

        self::assertStatus(200, $this->api);
        self::assertNull($this->api->json()['token']);
        $cookies = $response->headers->getCookies();
        self::assertCount(1, $cookies);
        $cookie = $cookies[0];
        self::assertSame('__Host-conventionist', $cookie->getName());
        self::assertSame(SessionCookie::NAME, $cookie->getName());
        self::assertTrue($cookie->isHttpOnly());
        self::assertTrue($cookie->isSecure());
        self::assertSame(Cookie::SAMESITE_LAX, $cookie->getSameSite());
        self::assertSame('/', $cookie->getPath());
        self::assertNull($cookie->getDomain());

        $this->api->withToken($cookie->getValue(), Transport::Web)->get('/api/me');
        self::assertStatus(200, $this->api);

        // Un jeton de cookie n'est pas accepté en Bearer, et inversement (SEC-11).
        $this->api->withToken($cookie->getValue(), Transport::App)->get('/api/me');
        self::assertStatus(401, $this->api);
    }

    /**
     * SEC-22 : un seul message d'échec, que le compte existe ou non.
     */
    public function testFailureIsIdenticalForUnknownAccountAndWrongPassword(): void
    {
        $this->api->createUser('ana@example.test');

        $wrong = $this->api->anonymous()->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => 'Mauvais-mot-de-passe-1']);
        $wrongBody = $this->api->json();
        $unknown = $this->api->post('/api/auth/login', ['email' => 'inconnu@example.test', 'password' => 'Mauvais-mot-de-passe-1']);

        self::assertSame(401, $wrong->getStatusCode());
        self::assertSame(401, $unknown->getStatusCode());
        self::assertSame($wrongBody, $this->api->json());
        self::assertSame('invalid_credentials', $this->api->code());
    }

    /**
     * Les états « non vérifié » et « désactivé » ne sont révélés qu'après un mot de passe correct.
     */
    public function testDisabledAccountIsOnlyRevealedWithTheRightPassword(): void
    {
        $user = $this->api->createUser('ana@example.test');
        $user->disable(new \DateTimeImmutable(self::NOW));
        $this->api->em()->flush();

        $this->api->anonymous()->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => 'Mauvais-mot-de-passe-1']);
        self::assertStatus(401, $this->api);
        self::assertSame('invalid_credentials', $this->api->code());

        $this->api->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => ApiTester::PASSWORD]);
        self::assertStatus(403, $this->api);
        self::assertSame('account_disabled', $this->api->code());
    }

    /**
     * Annexe A : délai progressif par compte, plafonné à 30 s, sans jamais bloquer le compte.
     */
    public function testProgressiveDelayPerAccountNeverLocksTheAccount(): void
    {
        $this->api->createUser('ana@example.test');
        $this->api->anonymous();

        for ($i = 0; $i < 3; ++$i) {
            $this->api->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => 'Mauvais-mot-de-passe-1']);
            self::assertStatus(401, $this->api);
        }

        // Le bon mot de passe doit lui aussi attendre : le délai ne dépend pas de ce qui est saisi.
        $response = $this->api->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => ApiTester::PASSWORD]);
        self::assertStatus(429, $this->api);
        self::assertSame('rate_limited', $this->api->code());
        $retryAfter = (int) $response->headers->get('Retry-After');
        self::assertGreaterThan(0, $retryAfter);
        self::assertLessThanOrEqual(30, $retryAfter);

        static::mockTime('+'.$retryAfter.' seconds');
        $this->api->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => ApiTester::PASSWORD]);
        self::assertStatus(200, $this->api);

        // Même après de très nombreux échecs, l'attente reste plafonnée à 30 s.
        for ($i = 0; $i < 12; ++$i) {
            static::mockTime('+31 seconds');
            $this->api->anonymous()->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => 'Mauvais-mot-de-passe-1']);
            self::assertStatus(401, $this->api);
        }
        $response = $this->api->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => ApiTester::PASSWORD]);
        self::assertStatus(429, $this->api);
        self::assertLessThanOrEqual(30, (int) $response->headers->get('Retry-After'));
        static::mockTime('+30 seconds');
        $this->api->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => ApiTester::PASSWORD]);
        self::assertStatus(200, $this->api);
    }

    public function testLogoutRevokesTheSessionAndClearsTheCookie(): void
    {
        $user = $this->api->createUser('ana@example.test');

        $response = $this->api->as($user, Transport::Web)->post('/api/auth/logout');
        self::assertStatus(204, $this->api);
        $cookies = $response->headers->getCookies();
        self::assertCount(1, $cookies);
        self::assertSame(SessionCookie::NAME, $cookies[0]->getName());
        self::assertTrue($cookies[0]->isCleared());

        $this->api->get('/api/me');
        self::assertStatus(401, $this->api);
        self::assertSame('session_invalid', $this->api->code());
    }

    public function testLoginWhileAuthenticatedIsRefused(): void
    {
        $user = $this->api->createUser('ana@example.test');

        $this->api->as($user)->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => ApiTester::PASSWORD]);
        self::assertStatus(409, $this->api);
        self::assertSame('already_authenticated', $this->api->code());
    }

    public function testLastLoginIsRecordedAndAudited(): void
    {
        $user = $this->api->createUser('ana@example.test');

        $this->api->anonymous()->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => ApiTester::PASSWORD]);

        $user = $this->api->reload($user);
        self::assertSame(self::NOW, $user->getLastLoginAt()?->format('Y-m-d H:i:s'));
        self::assertSame(1, $this->api->dbInt("SELECT COUNT(*) FROM audit_log WHERE action = 'auth.login'"));
    }
}

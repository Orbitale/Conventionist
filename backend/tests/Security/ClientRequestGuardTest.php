<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Account\Session\Transport;
use App\Security\Session\SessionCookie;
use App\Tests\Security\Tooling\ApiTestCase;
use App\Tests\Security\Tooling\ApiTester;

/**
 * SEC-11 / SEC-13 : règles de transport, CSRF et CORS.
 */
final class ClientRequestGuardTest extends ApiTestCase
{
    public function testCookieAndBearerTogetherAreRejected(): void
    {
        $user = $this->api->createUser('ana@example.test');
        $bearer = $this->api->openSession($user, Transport::App);

        $this->api->as($user, Transport::Web)->get('/api/me', ['Authorization' => 'Bearer '.$bearer]);
        self::assertStatus(400, $this->api);
        self::assertSame('ambiguous_credentials', $this->api->code());
    }

    public function testCookieWriteWithoutOriginIsRejectedAndHasNoEffect(): void
    {
        $user = $this->api->createUser('ana@example.test');

        $this->api->as($user, Transport::Web)->post('/api/auth/logout', [], ['Origin' => null]);
        self::assertStatus(403, $this->api);
        self::assertSame('csrf_rejected', $this->api->code());

        // La session n'a pas été révoquée.
        $this->api->get('/api/me');
        self::assertStatus(200, $this->api);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('foreignOrigins')]
    public function testCookieWriteFromAnotherOriginIsRejected(string $origin): void
    {
        $user = $this->api->createUser('ana@example.test');

        $this->api->as($user, Transport::Web)->post('/api/auth/logout', [], ['Origin' => $origin]);
        self::assertStatus(403, $this->api);
        self::assertSame('csrf_rejected', $this->api->code());
        $this->api->get('/api/me');
        self::assertStatus(200, $this->api);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function foreignOrigins(): iterable
    {
        yield 'autre site' => ['https://evil.example'];
        yield 'sous-domaine trompeur' => ['http://localhost.evil.example'];
        yield 'autre port' => ['http://localhost:8080'];
        yield 'autre schéma' => ['https://localhost'];
        yield 'origine opaque' => ['null'];
    }

    public function testCookieWithoutClientHeaderIsRejected(): void
    {
        $user = $this->api->createUser('ana@example.test');

        $this->api->as($user, Transport::Web)->get('/api/me', ['X-Conventionist-Client' => null]);
        self::assertStatus(403, $this->api);
        self::assertSame('csrf_rejected', $this->api->code());
    }

    /**
     * Un formulaire HTML ne peut envoyer que trois types de contenu « simples » : un cookie n'est
     * accepté en écriture qu'avec du JSON.
     */
    public function testCookieWriteWithAFormContentTypeIsRejected(): void
    {
        $user = $this->api->createUser('ana@example.test');

        foreach (['text/plain', 'application/x-www-form-urlencoded', 'multipart/form-data; boundary=x'] as $type) {
            $this->api->as($user, Transport::Web)->post('/api/auth/logout', [], ['Content-Type' => $type]);
            self::assertStatus(403, $this->api, $type);
            self::assertSame('csrf_rejected', $this->api->code());
        }
    }

    public function testBearerRequiresTheAppClientHeader(): void
    {
        $user = $this->api->createUser('ana@example.test');

        $this->api->as($user)->get('/api/me', ['X-Conventionist-Client' => 'web']);
        self::assertStatus(400, $this->api);
        self::assertSame('client_mismatch', $this->api->code());

        $this->api->get('/api/me', ['X-Conventionist-Client' => 'autre']);
        self::assertStatus(400, $this->api);
        self::assertSame('invalid_client_header', $this->api->code());
    }

    public function testWritesRequireTheClientHeaderEvenAnonymous(): void
    {
        $this->api->anonymous()->post('/api/auth/forgot-password', ['email' => 'ana@example.test'], ['X-Conventionist-Client' => null]);
        self::assertStatus(400, $this->api);
        self::assertSame('client_header_required', $this->api->code());

        // Seule tolérance : une lecture anonyme sans en-tête.
        $this->api->get('/api/instance', ['X-Conventionist-Client' => null]);
        self::assertStatus(200, $this->api);
    }

    public function testAnonymousWebLoginRequiresTheSiteOrigin(): void
    {
        $this->api->createUser('ana@example.test');

        // CSRF de connexion : un autre site ne peut pas ouvrir une session dans ce navigateur.
        $response = $this->api->anonymous(Transport::Web)->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => ApiTester::PASSWORD], ['Origin' => 'https://evil.example']);
        self::assertStatus(403, $this->api);
        self::assertSame([], $response->headers->getCookies());
    }

    public function testInvalidSessionCookieIsCleared(): void
    {
        $this->api->client->getCookieJar()->clear();
        $response = $this->api->withToken(str_repeat('A', 43), Transport::Web)->get('/api/me');

        self::assertStatus(401, $this->api);
        self::assertSame('session_invalid', $this->api->code());
        $cookies = $response->headers->getCookies();
        self::assertCount(1, $cookies);
        self::assertSame(SessionCookie::NAME, $cookies[0]->getName());
        self::assertTrue($cookies[0]->isCleared());
    }

    /**
     * SEC-13 : aucune origine tierce n'obtient d'en-tête CORS, et jamais de joker avec identifiants.
     */
    public function testCorsDoesNotAllowForeignOrigins(): void
    {
        $this->api->client->request('OPTIONS', '/api/me', [], [], [
            'HTTP_ORIGIN' => 'https://evil.example',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type,x-conventionist-client',
        ]);
        $response = $this->api->client->getResponse();
        // Sans Access-Control-Allow-Origin, le navigateur refuse la requête, identifiants ou non.
        self::assertNull($response->headers->get('Access-Control-Allow-Origin'));

        $response = $this->api->anonymous()->get('/api/instance', ['Origin' => 'https://evil.example']);
        self::assertNull($response->headers->get('Access-Control-Allow-Origin'));
    }

    public function testAuthenticatedResponsesAreNeverCacheable(): void
    {
        $user = $this->api->createUser('ana@example.test');

        $response = $this->api->as($user)->get('/api/me');
        $cacheControl = (string) $response->headers->get('Cache-Control');
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringNotContainsString('public', $cacheControl);
    }

    public function testErrorsAreProblemJsonWithoutInternals(): void
    {
        $response = $this->api->anonymous()->get('/api/me');
        self::assertStatus(401, $this->api);
        self::assertSame('authentication_required', $this->api->code());
        self::assertStringContainsString('application/problem+json', (string) $response->headers->get('Content-Type'));
        self::assertArrayNotHasKey('trace', $this->api->json());
    }
}

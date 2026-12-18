<?php

declare(strict_types=1);

namespace App\Tests\Account;

use App\Tests\Security\Tooling\ApiTestCase;
use App\Tests\Security\Tooling\ApiTester;

final class PasswordTest extends ApiTestCase
{
    private const string NEW_PASSWORD = 'Nouvelle-Phrase-Secrete-73';

    /**
     * SEC-22 : même réponse que l'adresse ait un compte ou non.
     */
    public function testForgotPasswordAnswersIdentically(): void
    {
        $this->api->createUser('ana@example.test');

        $known = $this->api->anonymous()->post('/api/auth/forgot-password', ['email' => 'ana@example.test']);
        $unknown = $this->api->post('/api/auth/forgot-password', ['email' => 'inconnu@example.test']);
        $invalid = $this->api->post('/api/auth/forgot-password', ['email' => 'pas une adresse']);

        self::assertSame(202, $known->getStatusCode());
        foreach ([$unknown, $invalid] as $other) {
            self::assertSame($known->getStatusCode(), $other->getStatusCode());
            self::assertSame($known->getContent(), $other->getContent());
        }
        self::assertCount(1, $this->emails());
    }

    public function testResetChangesThePasswordAndRevokesEverySession(): void
    {
        $user = $this->api->createUser('ana@example.test');
        $before = $this->api->openSession($user);

        $this->api->anonymous()->post('/api/auth/forgot-password', ['email' => 'ana@example.test']);
        $token = $this->tokenMailedTo('ana@example.test', 'link/reset-password');

        $this->api->post('/api/auth/reset-password', ['token' => $token, 'password' => 'faible']);
        self::assertStatus(422, $this->api);

        $this->api->post('/api/auth/reset-password', ['token' => $token, 'password' => self::NEW_PASSWORD]);
        self::assertStatus(204, $this->api);

        // Usage unique.
        $this->api->post('/api/auth/reset-password', ['token' => $token, 'password' => self::NEW_PASSWORD]);
        self::assertStatus(400, $this->api);
        self::assertSame('invalid_token', $this->api->code());

        $this->api->withToken($before)->get('/api/me');
        self::assertStatus(401, $this->api);

        $this->api->anonymous()->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => ApiTester::PASSWORD]);
        self::assertStatus(401, $this->api);
        $this->api->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => self::NEW_PASSWORD]);
        self::assertStatus(200, $this->api);
    }

    public function testResetLinkExpiresAfterOneHour(): void
    {
        $this->api->createUser('ana@example.test');
        $this->api->anonymous()->post('/api/auth/forgot-password', ['email' => 'ana@example.test']);
        $token = $this->tokenMailedTo('ana@example.test', 'link/reset-password');

        static::mockTime('+1 hour +1 second');
        $this->api->post('/api/auth/reset-password', ['token' => $token, 'password' => self::NEW_PASSWORD]);
        self::assertStatus(400, $this->api);
    }

    public function testChangePasswordKeepsThisSessionAndRevokesTheOthers(): void
    {
        $user = $this->api->createUser('ana@example.test');
        $other = $this->api->openSession($user);

        $this->api->as($user)->post('/api/me/change-password', ['password' => self::NEW_PASSWORD]);
        self::assertStatus(204, $this->api);
        $current = $this->api->token();

        $this->api->get('/api/me');
        self::assertStatus(200, $this->api);
        $this->api->withToken($other)->get('/api/me');
        self::assertStatus(401, $this->api);

        self::assertCount(1, $this->emails());
        self::assertSame('ana@example.test', $this->emails()[0]->getTo()[0]->getAddress());
        self::assertNotNull($current);
    }

    /**
     * SEC-24 : sans ressaisie récente du mot de passe, refus avec un motif exploitable.
     */
    public function testChangePasswordRequiresRecentAuthentication(): void
    {
        $user = $this->api->createUser('ana@example.test');

        $this->api->as($user, recentAuth: false)->post('/api/me/change-password', ['password' => self::NEW_PASSWORD]);
        self::assertStatus(403, $this->api);
        self::assertSame('reauthentication_required', $this->api->code());

        $this->api->post('/api/auth/reauthenticate', ['password' => 'Mauvais-mot-de-passe-1']);
        self::assertStatus(401, $this->api);
        $this->api->post('/api/me/change-password', ['password' => self::NEW_PASSWORD]);
        self::assertStatus(403, $this->api);

        $this->api->post('/api/auth/reauthenticate', ['password' => ApiTester::PASSWORD]);
        self::assertStatus(204, $this->api);
        $this->api->post('/api/me/change-password', ['password' => self::NEW_PASSWORD]);
        self::assertStatus(204, $this->api);
    }

    public function testRecentAuthenticationLastsTenMinutes(): void
    {
        $user = $this->api->createUser('ana@example.test');
        $this->api->as($user);

        static::mockTime('+9 minutes +59 seconds');
        $this->api->post('/api/me/totp/setup');
        self::assertStatus(200, $this->api);

        static::mockTime('+1 second');
        $this->api->post('/api/me/totp/setup');
        self::assertStatus(403, $this->api);
        self::assertSame('reauthentication_required', $this->api->code());
    }

    public function testReauthenticationRequiresTotpWhenEnabled(): void
    {
        $user = $this->api->createUser('ana@example.test', totp: true);
        $this->api->as($user, recentAuth: false);

        $this->api->post('/api/auth/reauthenticate', ['password' => ApiTester::PASSWORD]);
        self::assertStatus(401, $this->api);
        self::assertSame('totp_required', $this->api->code());

        $this->api->post('/api/auth/reauthenticate', ['password' => ApiTester::PASSWORD, 'totpCode' => ApiTester::totpCode()]);
        self::assertStatus(204, $this->api);
    }
}

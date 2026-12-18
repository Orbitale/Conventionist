<?php

declare(strict_types=1);

namespace App\Tests\Account;

use App\Entity\User;
use App\Security\Password\InMemoryCompromisedPasswordChecker;
use App\Tests\Security\Tooling\ApiTestCase;
use App\Tests\Security\Tooling\ApiTester;

final class RegistrationTest extends ApiTestCase
{
    private const array VALID = ['displayName' => 'Ana Martin', 'email' => 'Ana@Example.test', 'password' => ApiTester::PASSWORD, 'locale' => 'fr'];

    public function testRegisterThenVerifyThenLogin(): void
    {
        $response = $this->api->anonymous()->post('/api/auth/register', self::VALID);
        self::assertStatus(202, $this->api);
        self::assertSame('', $response->getContent());

        // Forme canonique (SEC-23) : domaine et partie locale en minuscules.
        $user = $this->api->em()->getRepository(User::class)->findOneBy(['email' => 'ana@example.test']);
        self::assertNotNull($user);
        self::assertFalse($user->isVerified());

        // Avant vérification, le compte n'a pas de mot de passe : même refus que pour une adresse
        // inconnue, sinon s'inscrire puis se connecter dirait si l'adresse avait déjà un compte.
        self::assertNull($user->getPassword());
        $this->api->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => ApiTester::PASSWORD]);
        self::assertStatus(401, $this->api);
        self::assertSame('invalid_credentials', $this->api->code());

        $token = $this->tokenMailedTo('ana@example.test', 'link/verify-email');
        $this->api->post('/api/auth/verify-email', ['token' => $token, 'password' => ApiTester::PASSWORD]);
        self::assertStatus(204, $this->api);

        // Usage unique (SEC-13).
        $this->api->post('/api/auth/verify-email', ['token' => $token, 'password' => ApiTester::PASSWORD]);
        self::assertStatus(400, $this->api);
        self::assertSame('invalid_token', $this->api->code());

        $this->api->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => ApiTester::PASSWORD]);
        self::assertStatus(200, $this->api);
        self::assertSame('Ana Martin', $this->api->reload($user)->getDisplayName());
    }

    /**
     * SEC-22 / CPT-01 : la réponse ne dit pas si l'adresse a déjà un compte.
     */
    public function testRegisteringAnExistingAddressAnswersIdentically(): void
    {
        $this->api->createUser('ana@example.test');

        $new = $this->api->anonymous()->post('/api/auth/register', ['email' => 'nouveau@example.test'] + self::VALID);
        $existing = $this->api->post('/api/auth/register', ['email' => 'ANA@example.test'] + self::VALID);

        self::assertSame($new->getStatusCode(), $existing->getStatusCode());
        self::assertSame($new->getContent(), $existing->getContent());
        self::assertSame($new->headers->get('Content-Type'), $existing->headers->get('Content-Type'));
        self::assertSame(1, $this->api->em()->getRepository(User::class)->count(['email' => 'ana@example.test']));
        // Aucun e-mail au compte existant et vérifié : rien à lui apprendre.
        self::assertCount(1, $this->emails());
    }

    public function testVerificationLinkExpiresAfter24Hours(): void
    {
        $this->api->anonymous()->post('/api/auth/register', self::VALID);
        $token = $this->tokenMailedTo('ana@example.test', 'link/verify-email');

        static::mockTime('+24 hours +1 second');
        $this->api->post('/api/auth/verify-email', ['token' => $token, 'password' => ApiTester::PASSWORD]);
        self::assertStatus(400, $this->api);
        self::assertSame('invalid_token', $this->api->code());
    }

    public function testResendVerificationAnswersIdenticallyForUnknownAddress(): void
    {
        $this->api->createUser('attente@example.test', verified: false);

        $known = $this->api->anonymous()->post('/api/auth/resend-verification', ['email' => 'attente@example.test']);
        $unknown = $this->api->post('/api/auth/resend-verification', ['email' => 'inconnu@example.test']);

        self::assertSame(202, $known->getStatusCode());
        self::assertSame($known->getStatusCode(), $unknown->getStatusCode());
        self::assertSame($known->getContent(), $unknown->getContent());
        self::assertCount(1, $this->emails());
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidPayloads')]
    public function testInvalidPayloadIsRejected(array $payload, string $property, string $code): void
    {
        $this->api->anonymous()->post('/api/auth/register', $payload + self::VALID);
        self::assertStatus(422, $this->api);
        $violations = $this->api->json()['violations'] ?? [];
        self::assertIsArray($violations);
        $found = array_filter($violations, static fn (mixed $v): bool => \is_array($v) && $property === $v['propertyPath'] && $code === $v['message']);
        self::assertNotEmpty($found, json_encode($violations, \JSON_THROW_ON_ERROR));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidPayloads(): iterable
    {
        yield 'mot de passe trop court' => [['password' => 'Court-1!'], 'password', 'password.too_short'];
        yield 'mot de passe trop long' => [['password' => str_repeat('aB3-', 33)], 'password', 'password.too_long'];
        yield 'mot de passe faible' => [['password' => 'passwordpassword'], 'password', 'password.too_weak'];
        yield 'adresse invalide' => [['email' => 'pas-une-adresse'], 'email', 'email.invalid'];
        yield 'adresse avec retour à la ligne' => [['email' => "ana@example.test\nBcc: x@example.test"], 'email', 'email.invalid'];
        yield 'nom avec caractère de contrôle' => [['displayName' => "Ana\u{202E}Martin"], 'displayName', 'name.forbidden_character'];
    }

    public function testCompromisedPasswordIsRejected(): void
    {
        InMemoryCompromisedPasswordChecker::$compromised = [ApiTester::PASSWORD];

        $this->api->anonymous()->post('/api/auth/register', self::VALID);
        self::assertStatus(422, $this->api);
        self::assertStringContainsString('password.compromised', (string) $this->api->client->getResponse()->getContent());
    }

    /**
     * SEC-21 : si le service de compromission ne répond pas, le mot de passe est accepté sur le
     * seul critère de robustesse, et l'incident est journalisé.
     */
    public function testBreachServiceFailureFallsBackToStrengthOnly(): void
    {
        InMemoryCompromisedPasswordChecker::$unavailable = true;

        $this->api->anonymous()->post('/api/auth/register', self::VALID);
        self::assertStatus(202, $this->api);
        self::assertSame(1, $this->api->dbInt("SELECT COUNT(*) FROM audit_log WHERE action = 'password.breach_check_failed'"));
    }

    public function testUnknownFieldIsRejected(): void
    {
        $this->api->anonymous()->post('/api/auth/register', self::VALID + ['roles' => ['ROLE_SUPER_ADMIN']]);
        self::assertStatus(400, $this->api);
        self::assertSame('unknown_field', $this->api->code());
        self::assertSame(0, $this->api->em()->getRepository(User::class)->count([]));
    }
}

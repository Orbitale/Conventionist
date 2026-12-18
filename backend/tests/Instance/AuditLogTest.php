<?php

declare(strict_types=1);

namespace App\Tests\Instance;

use App\Entity\User;
use App\Security\Audit\AuditLogger;
use App\Tests\Security\Tooling\ApiTestCase;
use App\Tests\Security\Tooling\ApiTester;
use App\Tests\Security\Tooling\Services;

/**
 * SEC-12 / INST-07 : journal d'audit.
 */
final class AuditLogTest extends ApiTestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->api->createUser('sa@example.test', [User::ROLE_SUPER_ADMIN], displayName: 'Sacha', totp: true);
    }

    public function testEntriesAreListedMostRecentFirstWithFilters(): void
    {
        $ana = $this->api->createUser('ana@example.test', displayName: 'Ana Martin');
        $this->api->anonymous()->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => ApiTester::PASSWORD]);
        static::mockTime('+1 minute');
        $this->api->as($this->admin)->post('/api/instance/users/'.$ana->getId()->toRfc4122().'/disable');

        $this->api->get('/api/instance/audit-logs');
        self::assertStatus(200, $this->api);
        self::assertSame('deny', $this->api->client->getResponse()->headers->get('X-Offline-Cache'));
        $entries = $this->api->json()['member'];
        self::assertIsArray($entries);
        self::assertIsArray($entries[0]);
        self::assertSame('account.disabled', $entries[0]['action']);
        self::assertSame('Sacha', $entries[0]['actorName']);
        self::assertSame($ana->getId()->toRfc4122(), $entries[0]['objectId']);
        self::assertSame('127.0.0.1', $entries[0]['clientAddress']);
        $keys = array_values(array_filter(array_keys($entries[0]), static fn (string $k): bool => !str_starts_with($k, '@')));
        sort($keys);
        self::assertSame(['action', 'actorId', 'actorName', 'clientAddress', 'data', 'id', 'objectId', 'objectType', 'occurredAt', 'occurrences', 'scopeId', 'scopeType', 'sessionId'], $keys);

        $this->api->get('/api/instance/audit-logs?action=auth.');
        self::assertSame(1, $this->api->json()['totalItems']);
        $this->api->get('/api/instance/audit-logs?action=account.disabled');
        self::assertSame(1, $this->api->json()['totalItems']);
        $this->api->get('/api/instance/audit-logs?actor='.$ana->getId()->toRfc4122());
        self::assertSame(1, $this->api->json()['totalItems']);
        $this->api->get('/api/instance/audit-logs?from='.rawurlencode('2027-03-20T10:00:30+00:00'));
        self::assertSame(1, $this->api->json()['totalItems']);
        // Même instant, écrit avec un décalage horaire : même résultat.
        $this->api->get('/api/instance/audit-logs?from='.rawurlencode('2027-03-20T12:00:30+02:00'));
        self::assertSame(1, $this->api->json()['totalItems']);
        $this->api->get('/api/instance/audit-logs?to='.rawurlencode('2027-03-20T10:00:30+00:00'));
        self::assertSame(1, $this->api->json()['totalItems']);
        $this->api->get('/api/instance/audit-logs?actor=pas-un-uuid');
        self::assertStatus(422, $this->api);
    }

    /**
     * Les échecs sont agrégés par adresse cliente et par heure, et ne contiennent jamais
     * l'identifiant ni le mot de passe saisis.
     */
    public function testFailuresAreAggregatedAndCarryNoCredentials(): void
    {
        $this->api->anonymous();
        foreach (['Premier-Essai-Secret-1', 'Second-Essai-Secret-2', 'Troisieme-Essai-Secret-3'] as $password) {
            $this->api->post('/api/auth/login', ['email' => 'victime@example.test', 'password' => $password]);
            self::assertStatus(401, $this->api);
        }

        $rows = $this->api->em()->getConnection()->fetchAllAssociative("SELECT * FROM audit_log WHERE action = 'auth.login_failed'");
        self::assertCount(1, $rows);
        self::assertSame(3, $this->api->dbInt("SELECT occurrences FROM audit_log WHERE action = 'auth.login_failed'"));
        $dump = json_encode($rows, \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('victime', $dump);
        self::assertStringNotContainsString('Essai-Secret', $dump);

        static::mockTime('+1 hour');
        $this->api->post('/api/auth/login', ['email' => 'victime@example.test', 'password' => 'Encore-Un-Essai-4']);
        self::assertSame(2, $this->api->dbInt("SELECT COUNT(*) FROM audit_log WHERE action = 'auth.login_failed'"));
    }

    public function testNoOperationModifiesOrDeletesTheLog(): void
    {
        $this->api->as($this->admin)->get('/api/instance/audit-logs');
        self::assertStatus(200, $this->api);

        foreach (['POST', 'PUT', 'DELETE'] as $method) {
            $this->api->request($method, '/api/instance/audit-logs');
            self::assertStatus(405, $this->api, $method);
        }
    }

    public function testReservedToSuperAdmins(): void
    {
        $this->api->as($this->api->createUser('admin@example.test', [User::ROLE_ADMIN]))->get('/api/instance/audit-logs');
        self::assertStatus(403, $this->api);
        $this->api->anonymous()->get('/api/instance/audit-logs');
        self::assertStatus(401, $this->api);
    }

    /**
     * Après la suppression d'un compte, ses entrées restent, sous un pseudonyme stable.
     */
    public function testDeletedActorIsPseudonymised(): void
    {
        $ana = $this->api->createUser('ana@example.test', displayName: 'Ana Martin');
        $this->api->as($ana)->post('/api/me/data-export');
        $this->api->post('/api/me/delete');
        self::assertStatus(204, $this->api);

        $this->api->as($this->admin)->get('/api/instance/audit-logs?action=account.');
        $dump = (string) $this->api->client->getResponse()->getContent();
        self::assertStringNotContainsString('Ana Martin', $dump);
        self::assertStringNotContainsString('ana@example.test', $dump);
        $names = array_unique(array_map(static fn (array $e): string => \is_string($e['actorName']) ? $e['actorName'] : '', $this->api->members()));
        self::assertCount(1, $names);
        self::assertNotSame('', $names[0]);
    }

    public function testRetentionIsTwelveMonths(): void
    {
        $audit = Services::get(static::getContainer(), AuditLogger::class);
        $audit->log('test.old');
        static::mockTime('+12 months +1 day');
        $audit->log('test.recent');

        static::getContainer()->get(\App\Account\Maintenance\AccountMaintenance::class)->__invoke();

        self::assertSame(['test.recent'], $this->api->em()->getConnection()->fetchFirstColumn("SELECT action FROM audit_log WHERE action LIKE 'test.%'"));
    }
}

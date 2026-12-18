<?php

declare(strict_types=1);

namespace App\Tests\Account;

use App\Entity\User;
use App\Tests\Security\Tooling\ApiTestCase;
use App\Tests\Security\Tooling\ApiTester;

final class DataAndDeletionTest extends ApiTestCase
{
    public function testDataExportContainsMyAccountAndNoSecret(): void
    {
        $user = $this->api->createUser('ana@example.test', totp: true);

        $response = $this->api->as($user)->post('/api/me/data-export');
        self::assertStatus(200, $this->api);
        $data = $this->api->json()['data'];
        self::assertIsArray($data);
        self::assertIsArray($data['account']);
        self::assertSame('ana@example.test', $data['account']['email']);
        self::assertArrayHasKey('sessions', $data);
        $raw = (string) $response->getContent();
        self::assertStringNotContainsString((string) $user->getPassword(), $raw);
        self::assertStringNotContainsString(ApiTester::TOTP_SECRET, $raw);
        self::assertStringNotContainsString((string) $this->api->token(), $raw);
    }

    public function testDataExportRequiresRecentAuthentication(): void
    {
        $user = $this->api->createUser('ana@example.test');

        $this->api->as($user, recentAuth: false)->post('/api/me/data-export');
        self::assertStatus(403, $this->api);
        self::assertSame('reauthentication_required', $this->api->code());
    }

    public function testDeletionAnonymizesTheAccountAndClosesEverything(): void
    {
        $user = $this->api->createUser('ana@example.test', displayName: 'Ana Martin');
        $id = $user->getId()->toRfc4122();
        $other = $this->api->openSession($user);

        $this->api->as($user)->post('/api/me/delete');
        self::assertStatus(204, $this->api);

        $this->api->get('/api/me');
        self::assertStatus(401, $this->api);
        $this->api->withToken($other)->get('/api/me');
        self::assertStatus(401, $this->api);

        $row = $this->api->em()->getConnection()->fetchAssociative('SELECT email, display_name, password, deleted_at FROM app_user WHERE id = :id', ['id' => $id]);
        self::assertIsArray($row);
        self::assertStringNotContainsString('ana', json_encode($row['email'], \JSON_THROW_ON_ERROR));
        self::assertSame(User::DELETED_DISPLAY_NAME, $row['display_name']);
        self::assertNull($row['password']);
        self::assertNotNull($row['deleted_at']);

        // Dernier e-mail à l'adresse (NOTIF-09) ; l'adresse redevient libre.
        self::assertSame('ana@example.test', $this->emails()[0]->getTo()[0]->getAddress());
        $this->api->anonymous()->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => ApiTester::PASSWORD]);
        self::assertStatus(401, $this->api);
        self::assertSame('invalid_credentials', $this->api->code());
    }

    public function testDeletionRequiresRecentAuthentication(): void
    {
        $user = $this->api->createUser('ana@example.test');

        $this->api->as($user, recentAuth: false)->post('/api/me/delete');
        self::assertStatus(403, $this->api);
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM app_user WHERE deleted_at IS NOT NULL'));
    }

    /**
     * ROL-05 : le dernier super-administrateur actif ne peut pas supprimer son compte.
     */
    public function testLastSuperAdminCannotDeleteTheirAccount(): void
    {
        $admin = $this->api->createUser('sa@example.test', [User::ROLE_SUPER_ADMIN], totp: true);

        $this->api->as($admin)->post('/api/me/delete');
        self::assertStatus(409, $this->api);
        self::assertSame('has_dependents', $this->api->code());
        $blockers = $this->api->json()['blockers'];
        self::assertIsArray($blockers);
        self::assertIsArray($blockers[0]);
        self::assertSame('last_super_admin', $blockers[0]['code']);

        $this->api->createUser('sa2@example.test', [User::ROLE_SUPER_ADMIN], totp: true);
        $this->api->post('/api/me/delete');
        self::assertStatus(204, $this->api);
    }
}

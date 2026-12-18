<?php

declare(strict_types=1);

namespace App\Tests\Instance;

use App\Entity\User;
use App\Tests\Security\Tooling\ApiTestCase;
use App\Tests\Security\Tooling\ApiTester;

/**
 * INST-03 à INST-05, ROL-05, ROL-07 : utilisateurs de l'instance.
 */
final class UsersTest extends ApiTestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->api->createUser('sa@example.test', [User::ROLE_SUPER_ADMIN], displayName: 'Sacha', totp: true);
    }

    public function testListSearchFilterAndPagination(): void
    {
        $this->api->createUser('ana@example.test', displayName: 'Ana Martin');
        $this->api->createUser('bob@example.test', [User::ROLE_ADMIN], displayName: 'Bob Durand');
        $this->api->createUser('attente@example.test', verified: false, displayName: 'Carla Attente');

        $this->api->as($this->admin)->get('/api/instance/users');
        self::assertStatus(200, $this->api);
        self::assertSame(4, $this->api->json()['totalItems']);
        $first = $this->api->members()[0];
        $keys = array_values(array_filter(array_keys($first), static fn (string $k): bool => !str_starts_with($k, '@')));
        sort($keys);
        self::assertSame(['createdAt', 'disabled', 'displayName', 'email', 'id', 'lastLoginAt', 'roles', 'totpEnabled', 'verified'], $keys);
        self::assertSame('deny', $this->api->client->getResponse()->headers->get('X-Offline-Cache'));

        $this->api->get('/api/instance/users?q=MARTIN');
        self::assertSame(1, $this->api->json()['totalItems']);
        $this->api->get('/api/instance/users?q=%25');
        self::assertSame(0, $this->api->json()['totalItems']);
        $this->api->get('/api/instance/users?role=ROLE_ADMIN');
        self::assertSame(1, $this->api->json()['totalItems']);
        $this->api->get('/api/instance/users?role=none');
        self::assertSame(2, $this->api->json()['totalItems']);
        $this->api->get('/api/instance/users?verified=false');
        self::assertSame(1, $this->api->json()['totalItems']);
        $this->api->get('/api/instance/users?itemsPerPage=2&page=2');
        self::assertStatus(200, $this->api);
        self::assertCount(2, $this->api->members());

        // Paramètre inconnu : refusé (SEC-05).
        $this->api->get('/api/instance/users?order[email]=asc');
        self::assertStatus(400, $this->api);
    }

    public function testDetailShowsTheAccount(): void
    {
        $ana = $this->api->createUser('ana@example.test', displayName: 'Ana Martin');
        $this->api->openSession($ana);

        $this->api->as($this->admin)->get('/api/instance/users/'.$ana->getId()->toRfc4122());
        self::assertStatus(200, $this->api);
        self::assertSame('ana@example.test', $this->api->json()['email']);
        self::assertSame(1, $this->api->json()['activeSessions']);
        self::assertSame([], $this->api->json()['relations']);

        $this->api->get('/api/instance/users/01900000-0000-7000-8000-000000000000');
        self::assertStatus(404, $this->api);
    }

    public function testUsersAreReservedToSuperAdmins(): void
    {
        $ana = $this->api->createUser('ana@example.test');
        $admin = $this->api->createUser('admin@example.test', [User::ROLE_ADMIN]);

        foreach ([$ana, $admin] as $actor) {
            $this->api->as($actor)->get('/api/instance/users');
            self::assertStatus(403, $this->api);
            $this->api->get('/api/instance/users/'.$ana->getId()->toRfc4122());
            self::assertStatus(403, $this->api);
            $this->api->post('/api/instance/users/'.$ana->getId()->toRfc4122().'/disable');
            self::assertStatus(403, $this->api);
            $this->api->post('/api/instance/users/'.$ana->getId()->toRfc4122().'/grant-role', ['role' => 'ROLE_ADMIN']);
            self::assertStatus(403, $this->api);
        }
        self::assertFalse($this->api->reload($ana)->isDisabled());
        self::assertSame([], $this->api->reload($ana)->getStoredRoles());
    }

    /**
     * INST-04 : invitation de compte ; le compte ne naît qu'à l'acceptation, vérifié.
     */
    public function testInviteAnAccountThenAccept(): void
    {
        $response = $this->api->as($this->admin)->post('/api/instance/users/invite', ['email' => 'Nouvelle@Example.test', 'displayName' => 'Nora', 'role' => 'admin']);
        self::assertStatus(202, $this->api);
        self::assertSame('', $response->getContent());
        self::assertNull($this->api->em()->getRepository(User::class)->findOneBy(['email' => 'nouvelle@example.test']));

        // Aucun texte saisi par un tiers dans l'e-mail (SEC-29) : pas même le nom proposé.
        $mail = $this->emails()[0];
        self::assertStringNotContainsString('Nora', (string) $mail->getTextBody());
        self::assertStringNotContainsString('Sacha', (string) $mail->getTextBody());

        $token = $this->tokenMailedTo('nouvelle@example.test', 'link/account-invitation');
        $this->api->anonymous()->post('/api/auth/accept-account-invitation', ['token' => $token, 'password' => 'faible']);
        self::assertStatus(422, $this->api);
        $this->api->post('/api/auth/accept-account-invitation', ['token' => $token, 'password' => ApiTester::PASSWORD]);
        self::assertStatus(204, $this->api);

        $user = $this->api->em()->getRepository(User::class)->findOneBy(['email' => 'nouvelle@example.test']);
        self::assertNotNull($user);
        self::assertTrue($user->isVerified());
        self::assertSame([User::ROLE_ADMIN], $user->getStoredRoles());
        self::assertSame('Nora', $user->getDisplayName());

        $this->api->post('/api/auth/accept-account-invitation', ['token' => $token, 'password' => ApiTester::PASSWORD]);
        self::assertStatus(400, $this->api);
    }

    public function testAccountInvitationExpiresAfter48Hours(): void
    {
        $this->api->as($this->admin)->post('/api/instance/users/invite', ['email' => 'nouvelle@example.test', 'displayName' => 'Nora']);
        $token = $this->tokenMailedTo('nouvelle@example.test', 'link/account-invitation');

        static::mockTime('+48 hours +1 second');
        $this->api->anonymous()->post('/api/auth/accept-account-invitation', ['token' => $token, 'password' => ApiTester::PASSWORD]);
        self::assertStatus(400, $this->api);
    }

    public function testInvitingAnExistingAddressAnswersIdenticallyAndNeverSuperAdmin(): void
    {
        $this->api->createUser('ana@example.test');

        $existing = $this->api->as($this->admin)->post('/api/instance/users/invite', ['email' => 'ana@example.test', 'displayName' => 'Ana']);
        $new = $this->api->post('/api/instance/users/invite', ['email' => 'nouvelle@example.test', 'displayName' => 'Nora']);
        self::assertSame(202, $existing->getStatusCode());
        self::assertSame($existing->getContent(), $new->getContent());
        self::assertCount(1, $this->emails());

        $this->api->post('/api/instance/users/invite', ['email' => 'chef@example.test', 'displayName' => 'Chef', 'role' => 'super_admin']);
        self::assertStatus(422, $this->api);
    }

    /**
     * ROL-05 : rôles globaux, sous ré-authentification.
     */
    public function testGrantAndRevokeGlobalRoles(): void
    {
        $ana = $this->api->createUser('ana@example.test');
        $path = '/api/instance/users/'.$ana->getId()->toRfc4122();

        $this->api->as($this->admin, recentAuth: false)->post($path.'/grant-role', ['role' => 'ROLE_ADMIN']);
        self::assertStatus(403, $this->api);
        self::assertSame('reauthentication_required', $this->api->code());

        $this->api->as($this->admin)->post($path.'/grant-role', ['role' => 'ROLE_ADMIN']);
        self::assertStatus(200, $this->api);
        self::assertSame(['ROLE_ADMIN'], $this->api->json()['roles']);

        // Super-administrateur : seulement un compte vérifié, actif, avec second facteur actif.
        $this->api->post($path.'/grant-role', ['role' => 'ROLE_SUPER_ADMIN']);
        self::assertStatus(409, $this->api);
        self::assertSame('super_admin_requirements', $this->api->code());

        $this->api->enableTotp($ana);
        $this->api->post($path.'/grant-role', ['role' => 'ROLE_SUPER_ADMIN']);
        self::assertStatus(200, $this->api);

        $this->api->post($path.'/revoke-role', ['role' => 'ROLE_SUPER_ADMIN']);
        self::assertStatus(200, $this->api);
        self::assertSame(['ROLE_ADMIN'], $this->api->json()['roles']);

        $this->api->post($path.'/grant-role', ['role' => 'ROLE_USER']);
        self::assertStatus(422, $this->api);

        self::assertSame(2, $this->api->dbInt("SELECT COUNT(*) FROM audit_log WHERE action = 'account.role_granted'"));
    }

    public function testNobodyChangesTheirOwnRolesOrDisablesThemselves(): void
    {
        $this->api->createUser('sa2@example.test', [User::ROLE_SUPER_ADMIN], totp: true);
        $path = '/api/instance/users/'.$this->admin->getId()->toRfc4122();

        $this->api->as($this->admin)->post($path.'/revoke-role', ['role' => 'ROLE_SUPER_ADMIN']);
        self::assertStatus(409, $this->api);
        self::assertSame('own_account', $this->api->code());
        $this->api->post($path.'/grant-role', ['role' => 'ROLE_ADMIN']);
        self::assertStatus(409, $this->api);
        $this->api->post($path.'/disable');
        self::assertStatus(409, $this->api);
        self::assertSame('own_account', $this->api->code());
    }

    /**
     * ROL-05 : le dernier super-administrateur actif ne peut être ni retiré ni désactivé.
     */
    public function testLastActiveSuperAdminIsProtected(): void
    {
        // Le second super-administrateur est le seul « actif » : l'autre est désactivé.
        $second = $this->api->createUser('sa2@example.test', [User::ROLE_SUPER_ADMIN], totp: true);
        $this->api->as($second);
        $this->api->em()->getConnection()->update('app_user', ['disabled_at' => self::NOW], ['id' => $this->admin->getId()->toRfc4122()]);
        $this->api->em()->clear();

        // Il ne peut pas se retirer lui-même (own_account), et personne d'autre n'est actif : le
        // cas « un autre SA retire le dernier » est couvert par le test de concurrence.
        $this->api->post('/api/instance/users/'.$second->getId()->toRfc4122().'/revoke-role', ['role' => 'ROLE_SUPER_ADMIN']);
        self::assertStatus(409, $this->api);

        $this->api->post('/api/me/delete');
        self::assertStatus(409, $this->api);
        self::assertSame('has_dependents', $this->api->code());
    }

    /**
     * ROL-07 : désactivation — sessions révoquées, connexion refusée ; réactivation.
     */
    public function testDisableThenEnable(): void
    {
        $ana = $this->api->createUser('ana@example.test');
        $session = $this->api->openSession($ana);
        $path = '/api/instance/users/'.$ana->getId()->toRfc4122();

        $this->api->as($this->admin)->post($path.'/disable');
        self::assertStatus(200, $this->api);
        self::assertTrue($this->api->json()['disabled']);
        self::assertSame('ana@example.test', $this->emails()[0]->getTo()[0]->getAddress());

        $this->api->withToken($session)->get('/api/me');
        self::assertStatus(401, $this->api);
        $this->api->anonymous()->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => ApiTester::PASSWORD]);
        self::assertStatus(403, $this->api);
        self::assertSame('account_disabled', $this->api->code());
        // Un compte désactivé ne reçoit pas de lien de réinitialisation.
        $this->api->post('/api/auth/forgot-password', ['email' => 'ana@example.test']);
        self::assertCount(1, $this->emails());

        $this->api->as($this->admin)->post($path.'/enable');
        self::assertStatus(200, $this->api);
        $this->api->anonymous()->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => ApiTester::PASSWORD]);
        self::assertStatus(200, $this->api);
    }

    public function testForcePasswordResetAndRevokeSessions(): void
    {
        $ana = $this->api->createUser('ana@example.test');
        $session = $this->api->openSession($ana);
        $path = '/api/instance/users/'.$ana->getId()->toRfc4122();

        $this->api->as($this->admin)->post($path.'/revoke-sessions');
        self::assertStatus(200, $this->api);
        $this->api->withToken($session)->get('/api/me');
        self::assertStatus(401, $this->api);

        $this->api->as($this->admin)->post($path.'/force-password-reset');
        self::assertStatus(200, $this->api);
        $this->api->anonymous()->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => ApiTester::PASSWORD]);
        self::assertStatus(401, $this->api);

        $token = $this->tokenMailedTo('ana@example.test', 'link/reset-password');
        $this->api->post('/api/auth/reset-password', ['token' => $token, 'password' => 'Nouvelle-Phrase-Secrete-73']);
        self::assertStatus(204, $this->api);
    }

    public function testResendVerification(): void
    {
        $pending = $this->api->createUser('attente@example.test', verified: false);
        $ana = $this->api->createUser('ana@example.test');

        $this->api->as($this->admin)->post('/api/instance/users/'.$pending->getId()->toRfc4122().'/resend-verification');
        self::assertStatus(200, $this->api);
        self::assertCount(1, $this->emails());

        $this->api->post('/api/instance/users/'.$ana->getId()->toRfc4122().'/resend-verification');
        self::assertStatus(409, $this->api);
        self::assertSame('already_verified', $this->api->code());
    }

    public function testDeletedAccountsDisappear(): void
    {
        $ana = $this->api->createUser('ana@example.test');
        $this->api->as($ana)->post('/api/me/delete');
        self::assertStatus(204, $this->api);

        $this->api->as($this->admin)->get('/api/instance/users');
        self::assertSame(1, $this->api->json()['totalItems']);
        $this->api->get('/api/instance/users/'.$ana->getId()->toRfc4122());
        self::assertStatus(404, $this->api);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Account\Invitation\Testing\SandboxInvitationType;
use App\Entity\User;
use App\Tests\Security\Tooling\ApiTestCase;
use App\Tests\Security\Tooling\ApiTester;
use App\Tests\Security\Tooling\RateLimits;

/**
 * ROL-04 : mécanisme commun d'invitation à un rôle contextuel, éprouvé avec le type de test.
 */
final class InvitationTest extends ApiTestCase
{
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        SandboxInvitationType::resetState();
        $this->owner = $this->api->createUser('proprietaire@example.test', displayName: 'Odile');
    }

    /**
     * @return array<string, string>
     */
    private function payload(string $email): array
    {
        return ['type' => SandboxInvitationType::CODE, 'targetId' => $this->owner->getId()->toRfc4122(), 'email' => $email];
    }

    public function testInviteThenAcceptFromTheList(): void
    {
        $guest = $this->api->createUser('invite@example.test', displayName: 'Inès');

        $response = $this->api->as($this->owner)->post('/api/invitations', $this->payload(' Invite@Example.test '));
        self::assertStatus(202, $this->api);
        self::assertSame('', $response->getContent());

        // Avant l'acceptation, aucun droit n'est donné.
        self::assertSame([], SandboxInvitationType::$granted);

        // L'e-mail ne contient aucun texte saisi par un tiers : ni le nom de l'invitant, ni un message (SEC-29).
        $mail = $this->emails()[0];
        self::assertSame('invite@example.test', $mail->getTo()[0]->getAddress());
        self::assertStringNotContainsString('Odile', (string) $mail->getTextBody().$mail->getSubject());

        // La liste côté gestionnaire ne montre que l'adresse saisie.
        $this->api->get('/api/invitations?type='.SandboxInvitationType::CODE.'&targetId='.$this->owner->getId()->toRfc4122());
        self::assertStatus(200, $this->api);
        $pending = $this->api->json()['member'];
        self::assertIsArray($pending);
        self::assertCount(1, $pending);
        self::assertIsArray($pending[0]);
        $keys = array_values(array_filter(array_keys($pending[0]), static fn (string $k): bool => !str_starts_with($k, '@')));
        sort($keys);
        self::assertSame(['createdAt', 'email', 'expiresAt', 'id', 'targetId', 'type'], $keys);
        self::assertSame('invite@example.test', $pending[0]['email']);

        $this->api->as($guest)->get('/api/me/invitations');
        $mine = $this->api->members();
        self::assertCount(1, $mine);
        self::assertSame('Atelier de test', $mine[0]['objectName']);
        self::assertIsString($mine[0]['id']);

        $this->api->post('/api/me/invitations/'.$mine[0]['id'].'/accept');
        self::assertStatus(204, $this->api);
        self::assertSame([[$this->owner->getId()->toRfc4122(), $guest->getId()->toRfc4122()]], SandboxInvitationType::$granted);

        // Le gestionnaire est prévenu de l'ajout effectif (NOTIF-07).
        self::assertSame('proprietaire@example.test', $this->emails()[1]->getTo()[0]->getAddress());

        // Une invitation acceptée ne peut pas resservir.
        $this->api->post('/api/me/invitations/'.$mine[0]['id'].'/accept');
        self::assertStatus(404, $this->api);
    }

    /**
     * SEC-22 : la réponse et les effets visibles sont les mêmes que l'adresse ait un compte ou non.
     */
    public function testInvitingAnswersIdenticallyWhetherTheAddressHasAnAccount(): void
    {
        $this->api->createUser('connu@example.test');

        $known = $this->api->as($this->owner)->post('/api/invitations', $this->payload('connu@example.test'));
        $unknown = $this->api->post('/api/invitations', $this->payload('inconnu@example.test'));

        self::assertSame(202, $known->getStatusCode());
        self::assertSame($known->getStatusCode(), $unknown->getStatusCode());
        self::assertSame($known->getContent(), $unknown->getContent());
        self::assertCount(2, $this->emails());
        self::assertSame($this->emails()[0]->getSubject(), $this->emails()[1]->getSubject());
        // Aucun compte n'est créé pour l'adresse inconnue.
        self::assertNull($this->api->em()->getRepository(User::class)->findOneBy(['email' => 'inconnu@example.test']));
    }

    public function testAcceptByLinkRequiresTheInvitedVerifiedAccount(): void
    {
        $guest = $this->api->createUser('invite@example.test');
        $stranger = $this->api->createUser('autre@example.test');
        $this->api->as($this->owner)->post('/api/invitations', $this->payload('invite@example.test'));
        $token = $this->tokenMailedTo('invite@example.test', 'link/invitation');

        // Aperçu public : le nom de l'objet seulement.
        $this->api->anonymous()->post('/api/invitations/preview', ['token' => $token]);
        self::assertStatus(200, $this->api);
        self::assertSame('Atelier de test', $this->api->json()['objectName']);

        $this->api->post('/api/invitations/accept', ['token' => $token]);
        self::assertStatus(401, $this->api);

        // Posséder le lien ne suffit pas : il faut le compte de l'adresse invitée.
        $this->api->as($stranger)->post('/api/invitations/accept', ['token' => $token]);
        self::assertStatus(403, $this->api);
        self::assertSame('invitation_address_mismatch', $this->api->code());
        self::assertSame([], SandboxInvitationType::$granted);

        $this->api->as($guest)->post('/api/invitations/accept', ['token' => $token]);
        self::assertStatus(204, $this->api);
        self::assertCount(1, SandboxInvitationType::granted());
    }

    public function testInvitationExpiresAfterSevenDays(): void
    {
        $guest = $this->api->createUser('invite@example.test');
        $this->api->as($this->owner)->post('/api/invitations', $this->payload('invite@example.test'));
        $token = $this->tokenMailedTo('invite@example.test', 'link/invitation');

        static::mockTime('+7 days +1 second');
        $this->api->as($guest)->post('/api/invitations/accept', ['token' => $token]);
        self::assertStatus(400, $this->api);
        self::assertSame('invalid_token', $this->api->code());
        $this->api->get('/api/me/invitations');
        self::assertSame([], $this->api->json()['member']);
    }

    public function testRevokedInvitationCannotBeAccepted(): void
    {
        $guest = $this->api->createUser('invite@example.test');
        $this->api->as($this->owner)->post('/api/invitations', $this->payload('invite@example.test'));
        $token = $this->tokenMailedTo('invite@example.test', 'link/invitation');
        $id = $this->api->dbString('SELECT id FROM invitation');

        $this->api->delete('/api/invitations/'.$id);
        self::assertStatus(204, $this->api);

        $this->api->as($guest)->post('/api/invitations/accept', ['token' => $token]);
        self::assertStatus(400, $this->api);
        self::assertSame([], SandboxInvitationType::$granted);
    }

    public function testDecline(): void
    {
        $guest = $this->api->createUser('invite@example.test');
        $this->api->as($this->owner)->post('/api/invitations', $this->payload('invite@example.test'));
        $id = $this->api->dbString('SELECT id FROM invitation');

        $this->api->as($guest)->post('/api/me/invitations/'.$id.'/decline');
        self::assertStatus(204, $this->api);
        $this->api->get('/api/me/invitations');
        self::assertSame([], $this->api->json()['member']);
        self::assertSame([], SandboxInvitationType::$granted);
    }

    /**
     * SEC-02 / SEC-03 : sans droit sur l'objet, 404 — même avec une charge invalide, et sans effet.
     */
    public function testWithoutRightOnTheTargetEverythingIsNotFound(): void
    {
        $stranger = $this->api->createUser('autre@example.test');
        $this->api->as($this->owner)->post('/api/invitations', $this->payload('invite@example.test'));
        $id = $this->api->dbString('SELECT id FROM invitation');
        $mails = \count($this->emails());

        $this->api->as($stranger)->post('/api/invitations', $this->payload('complice@example.test'));
        self::assertStatus(404, $this->api);
        $this->api->post('/api/invitations', $this->payload('pas une adresse'));
        self::assertStatus(404, $this->api);
        $this->api->get('/api/invitations?type='.SandboxInvitationType::CODE.'&targetId='.$this->owner->getId()->toRfc4122());
        self::assertStatus(404, $this->api);
        $this->api->delete('/api/invitations/'.$id);
        self::assertStatus(404, $this->api);
        $this->api->post('/api/invitations', ['type' => 'inconnu'] + $this->payload('x@example.test'));
        self::assertStatus(404, $this->api);

        self::assertCount($mails, $this->emails());
        self::assertSame(1, $this->api->dbInt("SELECT COUNT(*) FROM invitation WHERE status = 'pending'"));
    }

    public function testInvalidAddressIsAValidationErrorForTheManager(): void
    {
        $this->api->as($this->owner)->post('/api/invitations', $this->payload('pas une adresse'));
        self::assertStatus(422, $this->api);
    }

    public function testManagerInvitationRequiresRecentAuthentication(): void
    {
        $this->api->as($this->owner, recentAuth: false)->post('/api/invitations', $this->payload('invite@example.test'));
        self::assertStatus(403, $this->api);
        self::assertSame('reauthentication_required', $this->api->code());
        self::assertCount(0, $this->emails());
    }

    public function testInvitationsAreLimitedToTenPerHourAndAccount(): void
    {
        RateLimits::enable(static::getContainer(), 'invitation_account');
        $this->api->as($this->owner);

        for ($i = 0; $i < RateLimits::limit('invitation_account'); ++$i) {
            $this->api->post('/api/invitations', $this->payload('invite'.$i.'@example.test'));
            self::assertStatus(202, $this->api);
        }
        $this->api->post('/api/invitations', $this->payload('encore@example.test'));
        self::assertStatus(429, $this->api);

        static::mockTime('+1 hour +1 second');
        $this->api->post('/api/auth/reauthenticate', ['password' => ApiTester::PASSWORD]);
        $this->api->post('/api/invitations', $this->payload('encore@example.test'));
        self::assertStatus(202, $this->api);
    }

    /**
     * Un refus du domaine à l'acceptation (plafond atteint) laisse l'invitation en attente.
     */
    public function testGrantRefusalKeepsTheInvitationPending(): void
    {
        $guest = $this->api->createUser('invite@example.test');
        $this->api->as($this->owner)->post('/api/invitations', $this->payload('invite@example.test'));
        $id = $this->api->dbString('SELECT id FROM invitation');
        SandboxInvitationType::$full = true;

        $this->api->as($guest)->post('/api/me/invitations/'.$id.'/accept');
        self::assertStatus(409, $this->api);
        self::assertSame('limit_reached', $this->api->code());

        SandboxInvitationType::$full = false;
        $this->api->post('/api/me/invitations/'.$id.'/accept');
        self::assertStatus(204, $this->api);
    }

    /**
     * SEC-29 : une adresse qui a demandé à ne plus rien recevoir ne reçoit plus d'invitation.
     */
    public function testUnsubscribedAddressReceivesNothingMore(): void
    {
        $this->api->as($this->owner)->post('/api/invitations', $this->payload('invite@example.test'));
        $block = $this->tokenMailedTo('invite@example.test', 'link/unsubscribe');

        $this->api->anonymous()->post('/api/email-blocks', ['token' => $block]);
        self::assertStatus(204, $this->api);
        // L'adresse n'est pas stockée en clair dans la liste de blocage.
        self::assertStringNotContainsString('invite', $this->api->dbString('SELECT email_hash FROM email_block'));

        $this->api->as($this->owner)->post('/api/invitations', $this->payload('invite@example.test'));
        self::assertStatus(202, $this->api);
        self::assertCount(1, $this->emails());
    }

    /**
     * Le super-administrateur peut tout (ROL-06) ; son écriture sur un objet qu'il ne gère pas
     * est journalisée.
     */
    public function testSuperAdminOverrideIsAudited(): void
    {
        $admin = $this->api->createUser('sa@example.test', [User::ROLE_SUPER_ADMIN], totp: true);

        $this->api->as($admin)->post('/api/invitations', $this->payload('invite@example.test'));
        self::assertStatus(202, $this->api);

        $row = $this->api->em()->getConnection()->fetchAssociative("SELECT actor_id, object_id FROM audit_log WHERE action = 'super_admin.override'");
        self::assertIsArray($row);
        self::assertSame($admin->getId()->toRfc4122(), $row['actor_id']);
        self::assertSame($this->owner->getId()->toRfc4122(), $row['object_id']);

        // Une lecture n'est pas journalisée.
        $this->api->get('/api/invitations?type='.SandboxInvitationType::CODE.'&targetId='.$this->owner->getId()->toRfc4122());
        self::assertStatus(200, $this->api);
        self::assertSame(1, $this->api->dbInt("SELECT COUNT(*) FROM audit_log WHERE action = 'super_admin.override'"));
    }

    public function testSuperAdminWithoutTotpHasNoOverride(): void
    {
        $admin = $this->api->createUser('sa@example.test', [User::ROLE_SUPER_ADMIN]);

        $this->api->as($admin)->post('/api/invitations', $this->payload('invite@example.test'));
        self::assertStatus(404, $this->api);
    }
}

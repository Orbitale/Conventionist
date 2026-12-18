<?php

declare(strict_types=1);

namespace App\Tests\Account;

use App\Tests\Security\Tooling\ApiTestCase;
use App\Tests\Security\Tooling\ApiTester;

final class ProfileTest extends ApiTestCase
{
    public function testMeExposesExactlyTheDocumentedFields(): void
    {
        $user = $this->api->createUser('ana@example.test');

        $this->api->as($user)->get('/api/me');
        self::assertStatus(200, $this->api);
        $keys = array_values(array_filter(array_keys($this->api->json()), static fn (string $k): bool => !str_starts_with($k, '@')));
        sort($keys);
        self::assertSame(['canCreateEvent', 'canCreateVenue', 'demoLocked', 'displayName', 'id', 'leadsTeam', 'locale', 'managesEvent', 'managesVenue', 'ownEmail', 'recentAuthUntil', 'roles', 'superAdmin', 'totpEnabled', 'totpSetupRequired', 'version'], $keys);
    }

    public function testUpdateNameAndLocaleWithOptimisticLock(): void
    {
        $user = $this->api->createUser('ana@example.test');
        $this->api->as($user)->get('/api/me');
        $version = $this->api->json()['version'];

        $this->api->put('/api/me', ['displayName' => '  Ana Martin ', 'locale' => 'en', 'version' => $version]);
        self::assertStatus(200, $this->api);
        self::assertSame('Ana Martin', $this->api->json()['displayName']);
        self::assertSame('en', $this->api->json()['locale']);

        // Version périmée : 409, rien n'est écrit.
        $this->api->put('/api/me', ['displayName' => 'Autre', 'locale' => 'fr', 'version' => $version]);
        self::assertStatus(409, $this->api);
        self::assertSame('stale_object', $this->api->code());

        $this->api->put('/api/me', ['displayName' => 'Ana', 'locale' => 'xx', 'version' => $this->api->json()['currentVersion']]);
        self::assertStatus(422, $this->api);
    }

    public function testUpdateCannotChangeEmailOrRoles(): void
    {
        $user = $this->api->createUser('ana@example.test');

        $this->api->as($user)->put('/api/me', ['displayName' => 'Ana', 'locale' => 'fr', 'version' => 1, 'roles' => ['ROLE_SUPER_ADMIN']]);
        self::assertStatus(400, $this->api);
        self::assertSame('unknown_field', $this->api->code());

        $this->api->put('/api/me', ['displayName' => 'Ana', 'locale' => 'fr', 'version' => 1, 'email' => 'autre@example.test']);
        self::assertStatus(400, $this->api);
    }

    /**
     * CPT-06 : l'ancienne adresse est prévenue (lien d'annulation), la nouvelle confirme.
     */
    public function testEmailChangeIsConfirmedFromTheNewAddress(): void
    {
        $user = $this->api->createUser('ana@example.test');

        $this->api->as($user)->post('/api/me/change-email', ['email' => 'Nouvelle@Example.test']);
        self::assertStatus(202, $this->api);
        self::assertCount(2, $this->emails());

        // Rien ne change avant la confirmation.
        $this->api->get('/api/me');
        self::assertSame('ana@example.test', $this->api->json()['ownEmail']);

        $confirm = $this->tokenMailedTo('nouvelle@example.test', 'link/email-change');
        $this->api->anonymous()->post('/api/auth/confirm-email-change', ['token' => $confirm]);
        self::assertStatus(204, $this->api);

        $this->api->post('/api/auth/login', ['email' => 'nouvelle@example.test', 'password' => ApiTester::PASSWORD]);
        self::assertStatus(200, $this->api);
    }

    public function testEmailChangeCanBeCancelledFromTheOldAddressEvenAfterConfirmation(): void
    {
        $user = $this->api->createUser('ana@example.test');
        $this->api->as($user)->post('/api/me/change-email', ['email' => 'pirate@example.test']);
        $session = $this->api->token();
        $confirm = $this->tokenMailedTo('pirate@example.test', 'link/email-change');
        $cancel = $this->tokenMailedTo('ana@example.test', 'link/email-change-cancel');

        $this->api->anonymous()->post('/api/auth/confirm-email-change', ['token' => $confirm]);
        self::assertStatus(204, $this->api);

        $this->api->post('/api/auth/cancel-email-change', ['token' => $cancel]);
        self::assertStatus(204, $this->api);

        // Retour à l'ancienne adresse, toutes les sessions révoquées.
        $this->api->withToken($session)->get('/api/me');
        self::assertStatus(401, $this->api);
        $this->api->anonymous()->post('/api/auth/login', ['email' => 'ana@example.test', 'password' => ApiTester::PASSWORD]);
        self::assertStatus(200, $this->api);
    }

    public function testCancellingBeforeConfirmationInvalidatesTheConfirmationLink(): void
    {
        $user = $this->api->createUser('ana@example.test');
        $this->api->as($user)->post('/api/me/change-email', ['email' => 'pirate@example.test']);
        $confirm = $this->tokenMailedTo('pirate@example.test', 'link/email-change');
        $cancel = $this->tokenMailedTo('ana@example.test', 'link/email-change-cancel');

        $this->api->anonymous()->post('/api/auth/cancel-email-change', ['token' => $cancel]);
        self::assertStatus(204, $this->api);
        $this->api->post('/api/auth/confirm-email-change', ['token' => $confirm]);
        self::assertStatus(400, $this->api);
    }

    /**
     * SEC-22 : demander l'adresse d'un autre compte répond comme une demande normale.
     */
    public function testEmailChangeToATakenAddressAnswersIdentically(): void
    {
        $user = $this->api->createUser('ana@example.test');
        $this->api->createUser('prise@example.test');

        $taken = $this->api->as($user)->post('/api/me/change-email', ['email' => 'prise@example.test']);
        $free = $this->api->post('/api/me/change-email', ['email' => 'libre@example.test']);

        self::assertSame(202, $taken->getStatusCode());
        self::assertSame($taken->getStatusCode(), $free->getStatusCode());
        self::assertSame($taken->getContent(), $free->getContent());
        foreach ($this->emails() as $email) {
            self::assertNotSame('prise@example.test', $email->getTo()[0]->getAddress());
        }
    }

    public function testEmailChangeRequiresRecentAuthentication(): void
    {
        $user = $this->api->createUser('ana@example.test');

        $this->api->as($user, recentAuth: false)->post('/api/me/change-email', ['email' => 'nouvelle@example.test']);
        self::assertStatus(403, $this->api);
        self::assertSame('reauthentication_required', $this->api->code());
        self::assertCount(0, $this->emails());
    }

    /**
     * CPT-07 / CPT-09 : indicateurs de menus.
     */
    public function testMenuIndicatorsFollowGlobalAndContextualRoles(): void
    {
        $user = $this->api->createUser('ana@example.test');
        $this->api->as($user)->get('/api/me');
        foreach (['superAdmin', 'canCreateVenue', 'canCreateEvent', 'managesVenue', 'managesEvent', 'leadsTeam'] as $flag) {
            self::assertFalse($this->api->json()[$flag], $flag);
        }

        $now = new \DateTimeImmutable(self::NOW);
        $em = $this->api->em();
        $managed = $em->find(\App\Entity\User::class, $user->getId());
        self::assertNotNull($managed);
        $venue = new \App\Entity\Venue('Salle des fêtes', '1 rue de la Paix', $now);
        $em->persist($venue);
        $em->persist(new \App\Entity\VenueManager($venue, $managed, $now));
        $em->flush();

        $this->api->get('/api/me');
        self::assertTrue($this->api->json()['managesVenue']);
        self::assertFalse($this->api->json()['managesEvent']);
        self::assertFalse($this->api->json()['canCreateVenue']);

        $this->api->as($this->api->createUser('admin@example.test', ['ROLE_ADMIN']))->get('/api/me');
        self::assertTrue($this->api->json()['canCreateVenue']);
        self::assertTrue($this->api->json()['canCreateEvent']);
        self::assertFalse($this->api->json()['superAdmin']);

        // Un super-administrateur sans second facteur n'est pas annoncé comme tel.
        $this->api->as($this->api->createUser('sa@example.test', ['ROLE_SUPER_ADMIN']))->get('/api/me');
        self::assertFalse($this->api->json()['superAdmin']);
        self::assertTrue($this->api->json()['totpSetupRequired']);
    }
}

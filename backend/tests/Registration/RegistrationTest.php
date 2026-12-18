<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Entity\User;
use App\State\Registration\RegistrationMailer;
use App\State\Registration\RegistrationMaintenance;
use App\Tests\Security\Matrix\Actor;
use App\Tests\Security\Tooling\ApiTester;
use App\Tests\Security\Tooling\RateLimits;
use App\Tests\Security\Tooling\Services;
use Symfony\Component\Clock\Clock;

/**
 * Inscriptions du public, avec ou sans compte, par groupe, et liens signés (INS-01 à INS-11,
 * CPT-08, SEC-04, SEC-17, SEC-22).
 */
final class RegistrationTest extends HostingApiTestCase
{
    private int $clients = 0;

    public function testAnAccountRegistersAGroupAtOnce(): void
    {
        $this->actor(Actor::USER);
        $this->register(['name' => 'Famille Martin', 'partySize' => 3, 'companions' => ['Camille', ' ']]);
        self::assertStatus(201, $this->api);
        self::assertSame('confirmed', $this->api->json()['outcome']);
        $id = $this->api->string('registrationId');
        $this->api->get('/api/me/registrations/'.$id);
        self::assertSame([3, ['Camille'], true, 'confirmed'], [$this->api->json()['partySize'], $this->api->json()['companions'], $this->api->json()['editable'], $this->api->json()['status']]);
        self::assertSame(9, $this->seatsTaken());

        // INS-04 : s'inscrire de nouveau renvoie vers sa propre inscription.
        $this->register();
        self::assertConflict($this->api, 'already_registered');
        self::assertSame($id, $this->api->json()['registrationId']);

        // INS-07 : modifier dans la limite du groupe et des places, puis annuler et revenir.
        $path = '/api/me/registrations/'.$id;
        $this->api->put($path, ['name' => 'Famille Martin', 'partySize' => 5, 'version' => 1]);
        self::assertViolation($this->api, 'partySize', 'party_size.too_large');
        $this->api->put($path, ['name' => 'Famille Martin', 'partySize' => 1, 'companions' => ['Camille'], 'version' => 1]);
        self::assertViolation($this->api, 'companions', 'companions.too_many');
        // Seuls les accompagnants changent : la version avance.
        $this->api->put($path, ['name' => 'Famille Martin', 'partySize' => 3, 'companions' => ['Dominique'], 'version' => 1]);
        self::assertStatus(200, $this->api);
        self::assertSame(2, $this->api->json()['version']);
        $this->api->post($path.'/cancel', ['version' => 1]);
        self::assertConflict($this->api, 'stale_object');
        $this->api->post($path.'/cancel', ['version' => 2]);
        self::assertStatus(200, $this->api);
        self::assertSame(6, $this->seatsTaken());
        $this->register();
        self::assertStatus(201, $this->api);
    }

    public function testASessionNeverGoesOverItsCapacity(): void
    {
        $this->sql('UPDATE session SET capacity = 8 WHERE id = :id', ['id' => $this->id('sessionA')]);
        $this->actor(Actor::USER);
        $this->register(['partySize' => 3]);
        self::assertConflict($this->api, 'session_full');
        self::assertSame(2, $this->api->json()['seatsLeft']);
        $this->register(['partySize' => 2]);
        self::assertStatus(201, $this->api);
        $this->api->put('/api/me/registrations/'.$this->api->string('registrationId'), ['name' => 'Moi', 'partySize' => 3, 'version' => 1]);
        self::assertConflict($this->api, 'session_full');
        // Une séance pleine l'est aussi sur place, sauf dépassement confirmé par un gestionnaire.
        $this->actor(Actor::AN)->post('/api/sessions/'.$this->id('sessionA').'/attendees', ['name' => 'Sur place']);
        self::assertConflict($this->api, 'session_full');
        $manual = '/api/sessions/'.$this->id('sessionA').'/registrations';
        $this->actor(Actor::GE)->post($manual, ['name' => 'Invité']);
        self::assertConflict($this->api, 'session_full');
        $this->api->post($manual, ['name' => 'Invité', 'overrideCapacity' => true, 'contact' => $this->user(Actor::USER)->getEmail()]);
        self::assertStatus(201, $this->api);
        self::assertArrayNotHasKey('userId', $this->api->json());
        self::assertSame(9, $this->seatsTaken());
        $this->api->anonymous()->post('/api/public/registration-links/view', ['token' => $this->id('registrationManageToken')]);
        self::assertSame(0, $this->api->json()['seatsLeft']);
    }

    public function testWithoutAnAccountTheEmailLinkConfirmsThenManages(): void
    {
        $this->register(['email' => 'Nouvelle@Example.test', 'partySize' => 1, 'locale' => 'en'], anonymous: true);
        self::assertStatus(201, $this->api);
        self::assertSame(['outcome' => 'confirmation_sent'], $this->receipt());
        self::assertSame(7, $this->seatsTaken());
        self::assertStringContainsString('Confirm your registration', (string) $this->emails()[0]->getSubject());
        // SEC-29 : rien de saisi par la personne dans l'e-mail.
        self::assertStringNotContainsString('Nouvelle Inscription', (string) $this->emails()[0]->getTextBody());
        $confirm = $this->tokenMailedTo('nouvelle@example.test', RegistrationMailer::CONFIRM_PAGE);

        // Lire ne confirme rien (SEC-13).
        $this->link('view', $confirm);
        self::assertSame(['confirm', 'pending'], [$this->api->json()['purpose'], $this->api->json()['status']]);
        self::assertArrayHasKey('confirmBefore', $this->api->json());
        // Un lien de confirmation ne gère pas.
        $this->link('cancel', $confirm);
        self::assertStatus(400, $this->api);

        $this->link('confirm', $confirm);
        self::assertStatus(200, $this->api);
        self::assertSame('confirmed', $this->api->json()['status']);
        $this->link('confirm', $confirm);
        self::assertStatus(400, $this->api);

        $manage = $this->tokenMailedTo('nouvelle@example.test', RegistrationMailer::MANAGE_PAGE);
        $this->link('update', $manage, ['name' => 'Autre nom', 'partySize' => 2, 'companions' => ['Camille']]);
        self::assertStatus(200, $this->api);
        self::assertSame(8, $this->seatsTaken());
        $this->link('cancel', $manage);
        self::assertStatus(200, $this->api);
        self::assertSame(6, $this->seatsTaken());
        // SEC-17 : le lien meurt avec l'inscription.
        $this->link('view', $manage);
        self::assertStatus(400, $this->api);
        self::assertSame('invalid_token', $this->api->code());
    }

    public function testALateConfirmationIsRetriedAndFailsCleanlyWhenFull(): void
    {
        $this->register(['email' => 'tard@example.test'], anonymous: true);
        $token = $this->tokenMailedTo('tard@example.test', RegistrationMailer::CONFIRM_PAGE);
        static::mockTime('+16 minutes');
        // Les places ne sont plus retenues (celles de la demande du monde de référence non plus).
        self::assertSame(5, $this->seatsTaken());
        $this->sql('UPDATE session SET capacity = 5 WHERE id = :id', ['id' => $this->id('sessionA')]);
        $this->link('confirm', $token);
        self::assertConflict($this->api, 'session_full');
        self::assertSame(0, $this->api->json()['seatsLeft']);
        $this->sql('UPDATE session SET capacity = 6 WHERE id = :id', ['id' => $this->id('sessionA')]);
        $this->link('confirm', $token);
        self::assertStatus(200, $this->api);
    }

    /**
     * INS-04, SEC-04 : adresse inconnue, déjà inscrite, d'un compte, d'un compte inscrit, bloquée.
     */
    public function testTheAnswerNeverRevealsAnythingAboutAnAddress(): void
    {
        $addresses = [
            'inconnue@example.test' => 1,
            'link-valid@matrix.test' => 0,
            'pending@matrix.test' => 0,
            $this->user(Actor::USER)->getEmail() => 1,
            $this->user(Actor::PA_OWNER)->getEmail() => 0,
            'bloque@matrix.test' => 0,
            'blocked-a@matrix.test' => 0,
        ];
        foreach ($addresses as $email => $created) {
            $before = $this->api->dbInt('SELECT COUNT(*) FROM registration');
            // Chaque adresse depuis un client différent : le plafond par client n'est pas en cause.
            $this->freeClientAndPendingSeats();
            $this->register(['email' => $email], anonymous: true);
            self::assertStatus(201, $this->api, $email);
            self::assertSame(['outcome' => 'confirmation_sent'], $this->receipt(), $email);
            self::assertSame($created, $this->api->dbInt('SELECT COUNT(*) FROM registration') - $before, $email);
        }
        // L'adresse bloquée ne reçoit rien ; l'inscrit reçoit un nouveau lien de gestion.
        $recipients = array_map(static fn ($mail): string => $mail->getTo()[0]->getAddress(), $this->emails());
        self::assertNotContains('bloque@matrix.test', $recipients);
        self::assertNotContains('blocked-a@matrix.test', $recipients);
        $manage = $this->tokenMailedTo('link-valid@matrix.test', RegistrationMailer::MANAGE_PAGE);
        $this->link('view', $this->id('registrationManageToken'));
        self::assertStatus(400, $this->api);
        $this->link('view', $manage);
        self::assertStatus(200, $this->api);
        self::assertStringNotContainsString('link-valid', $this->api->content());

        foreach (['inconnue-encore@example.test', 'link-valid@matrix.test', $this->user(Actor::PA_OWNER)->getEmail()] as $email) {
            $this->api->anonymous()->post('/api/public/registration-links/recover', ['email' => $email]);
            self::assertStatus(202, $this->api);
            self::assertTrue($this->api->json()['accepted']);
            self::assertArrayNotHasKey('demoLink', $this->api->json());
        }
    }

    public function testPendingRequestsCannotFreezeTheGauge(): void
    {
        // Jauge 12 : 2 places « à confirmer » au plus, dont une déjà retenue.
        $this->register(['email' => 'a@example.test', 'partySize' => 2], anonymous: true);
        self::assertConflict($this->api, 'pending_limit');
        $this->register(['email' => 'a@example.test'], anonymous: true);
        self::assertStatus(201, $this->api);
        // Une demande non confirmée par client et par séance ; la renvoyer la remplace.
        $this->sql('UPDATE session SET capacity = 100 WHERE id = :id', ['id' => $this->id('sessionA')]);
        $this->register(['email' => 'b@example.test'], anonymous: true);
        self::assertConflict($this->api, 'pending_limit');
        $this->register(['email' => 'a@example.test', 'partySize' => 2], anonymous: true);
        self::assertStatus(201, $this->api);
        self::assertSame(1, $this->api->dbInt("SELECT COUNT(*) FROM registration WHERE email_canonical = 'a@example.test'"));
        // Confirmée, elle ne compte plus.
        $this->link('confirm', $this->tokenMailedTo('a@example.test', RegistrationMailer::CONFIRM_PAGE));
        self::assertStatus(200, $this->api);
        $this->register(['email' => 'b@example.test'], anonymous: true);
        self::assertStatus(201, $this->api);
    }

    /**
     * Le refus suivant du même client ne dit pas si la première adresse était connue.
     */
    public function testTheClientLimitIsNotAnOracle(): void
    {
        $this->register(['email' => 'link-valid@matrix.test'], anonymous: true);
        self::assertStatus(201, $this->api);
        $this->register(['email' => 'autre@example.test'], anonymous: true);
        self::assertConflict($this->api, 'pending_limit');
    }

    public function testAPersonHoldsALimitedNumberOfSeatsAtTheSameTime(): void
    {
        $this->actor(Actor::USER);
        $this->register(['partySize' => 3]);
        self::assertStatus(201, $this->api);
        // Même horaire : 3 + 2 > 4.
        $this->register(['partySize' => 2], session: 'sessionOtherA');
        self::assertConflict($this->api, 'person_limit');
        $this->register(['partySize' => 1], session: 'sessionOtherA');
        self::assertStatus(201, $this->api);
    }

    public function testBlockedPeopleHoneypotAndAccountOnlyEvents(): void
    {
        $this->api->as($this->user('BlockedA'));
        $this->register();
        self::assertConflict($this->api, 'registration_blocked');

        $before = $this->api->dbInt('SELECT COUNT(*) FROM registration');
        $this->register(['email' => 'robot@example.test', 'website' => 'https://spam.example'], anonymous: true);
        self::assertStatus(201, $this->api);
        self::assertSame($before, $this->api->dbInt('SELECT COUNT(*) FROM registration'));
        $this->register(anonymous: true);
        self::assertViolation($this->api, 'email', 'email.required');

        $this->sql('UPDATE event SET account_required_for_registration = true WHERE id = :id', ['id' => $this->id('eventA')]);
        $this->register(['email' => 'x@example.test'], anonymous: true);
        self::assertStatus(403, $this->api);
        self::assertSame('account_required', $this->api->code());
    }

    public function testThePublicFormIsRateLimited(): void
    {
        RateLimits::enable(static::getContainer(), 'public_form_ip');
        for ($i = 0; $i < RateLimits::limit('public_form_ip'); ++$i) {
            $this->api->anonymous()->post('/api/public/registration-links/recover', ['email' => 'x@example.test']);
            self::assertStatus(202, $this->api);
        }
        $this->register(['email' => 'x@example.test'], anonymous: true);
        self::assertStatus(429, $this->api);
    }

    public function testConfirmedRegistrationsJoinTheAccountOnlyOnceTheAddressIsProven(): void
    {
        // Confirmer avec l'adresse d'un compte vérifié rattache aussitôt.
        $user = $this->user(Actor::USER);
        $this->register(['email' => $user->getEmail()], anonymous: true);
        $this->link('confirm', $this->tokenMailedTo($user->getEmail(), RegistrationMailer::CONFIRM_PAGE));
        self::assertStatus(200, $this->api);
        self::assertSame(1, $this->api->dbInt('SELECT COUNT(*) FROM registration WHERE user_id = :u AND email_canonical IS NULL', ['u' => $user->getId()->toRfc4122()]));

        // Compte créé après coup : rien avant la vérification, puis seulement les confirmées.
        $this->api->anonymous()->post('/api/auth/register', ['email' => 'link-valid@matrix.test', 'password' => ApiTester::PASSWORD, 'displayName' => 'Porteuse', 'locale' => 'fr']);
        self::assertLessThan(300, $this->api->client->getResponse()->getStatusCode(), $this->api->content());
        $id = ['id' => $this->id('registrationLinkA')];
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM registration WHERE id = :id AND user_id IS NOT NULL', $id));
        $this->link('view', $this->id('registrationManageToken'));
        self::assertStatus(200, $this->api);
        $this->api->anonymous()->post('/api/auth/verify-email', ['token' => $this->tokenMailedTo('link-valid@matrix.test', 'link/verify-email'), 'password' => ApiTester::PASSWORD]);
        self::assertLessThan(300, $this->api->client->getResponse()->getStatusCode(), $this->api->content());
        self::assertSame(1, $this->api->dbInt('SELECT COUNT(*) FROM registration WHERE id = :id AND user_id IS NOT NULL', $id));
        // SEC-17 : le lien est révoqué au rattachement.
        $this->link('view', $this->id('registrationManageToken'));
        self::assertStatus(400, $this->api);
    }

    public function testAMovedOrCancelledSessionReachesItsRegistrants(): void
    {
        $path = '/api/sessions/'.$this->id('sessionA');
        $this->actor(Actor::GE)->post($path.'/cancel', ['version' => 1, 'reason' => 'Salle inondée']);
        self::assertStatus(200, $this->api);
        $mails = [];
        foreach ($this->emails() as $mail) {
            $mails[$mail->getTo()[0]->getAddress()] = (string) $mail->getTextBody();
        }
        self::assertStringContainsString('Salle inondée', $mails[$this->user(Actor::PA_OWNER)->getEmail()]);
        self::assertStringNotContainsString('Salle inondée', $mails['link-valid@matrix.test']);
        self::assertArrayNotHasKey('pending@matrix.test', $mails);
        $this->link('view', $this->id('registrationManageToken'));
        self::assertStatus(400, $this->api);
        $this->actor(Actor::PA_OWNER)->get('/api/me/registrations/'.$this->id('registrationA'));
        self::assertSame(['cancelled_by_organizer', false, 'Salle inondée'], [$this->api->json()['status'], $this->api->json()['editable'], $this->api->json()['cancellationReason']]);
        $this->api->get('/api/me/schedule');
        self::assertContains('registration', array_column($this->api->members(), 'kind'));
    }

    /**
     * PROG-10, NOTIF-04 : les inscrits suivent la séance, et le lien vaut jusqu'à sa nouvelle fin.
     */
    public function testAMovedSessionKeepsItsRegistrantsAndTellsThem(): void
    {
        $this->actor(Actor::GE)->post('/api/sessions/'.$this->id('sessionA').'/move', ['timeSlotId' => $this->id('timeSlotEmptyA'), 'version' => 1]);
        self::assertStatus(200, $this->api);
        self::assertSame(6, $this->seatsTaken());
        $recipients = array_map(static fn ($mail): string => $mail->getTo()[0]->getAddress(), $this->emails());
        self::assertContains($this->user(Actor::PA_OWNER)->getEmail(), $recipients);
        self::assertContains('link-valid@matrix.test', $recipients);
        self::assertNotContains('pending@matrix.test', $recipients);

        static::mockTime(new \DateTimeImmutable($this->at('+6 hours 30 minutes')));
        $this->link('view', $this->id('registrationManageToken'));
        self::assertStatus(200, $this->api);
        self::assertFalse($this->api->json()['editable'] ?? false);
        $this->link('cancel', $this->id('registrationManageToken'));
        self::assertConflict($this->api, 'session_started');
        static::mockTime(new \DateTimeImmutable($this->at('+7 hours 1 minute')));
        $this->link('view', $this->id('registrationManageToken'));
        self::assertStatus(400, $this->api);
    }

    /**
     * Une horloge en heure locale (+02:00) se compare aux instants enregistrés, pas à leur écriture :
     * mal typée, la date serait lue deux heures plus tard.
     */
    public function testInstantsAreComparedWhateverTheirOffset(): void
    {
        // La demande en attente retient encore sa place dix minutes, puis plus.
        $local = $this->world->now()->setTimezone(new \DateTimeZone('+02:00'));
        static::mockTime($local->modify('+10 minutes'));
        self::assertSame('+02:00', Clock::get()->now()->format('P'));
        $path = '/api/events/'.$this->id('eventA').'/registrations?sessionId='.$this->id('sessionA');
        $this->actor(Actor::GE)->get($path);
        self::assertContains($this->id('registrationPendingA'), array_column($this->api->members(), 'id'));
        $this->api->get('/api/events/'.$this->id('eventA').'/registrants?search=pending@');
        self::assertCount(1, self::rows($this->api->json()['member']));

        // Une heure avant la fin de la séance, elle est encore à venir ; une minute après, passée.
        $end = new \DateTimeImmutable($this->api->dbString('SELECT ends_at FROM session WHERE id = :id', ['id' => $this->id('sessionA')]));
        foreach (['-1 hour' => 'upcoming', '+1 minute' => 'past'] as $offset => $period) {
            static::mockTime($end->setTimezone(new \DateTimeZone('+02:00'))->modify($offset));
            $this->actor(Actor::PA_OWNER)->get('/api/me/registrations?period='.$period.'&eventId='.$this->id('eventA'));
            self::assertStatus(200, $this->api);
            self::assertContains($this->id('registrationA'), array_column($this->api->members(), 'id'), $period);
        }
    }

    public function testMyRegistrationsAreMineAndFiltered(): void
    {
        $this->actor(Actor::PA_OWNER)->get('/api/me/registrations?eventId='.$this->id('eventA'));
        self::assertEqualsCanonicalizing([$this->id('registrationA'), $this->id('registrationCancelledByOrgA')], array_column($this->api->members(), 'id'));
        $this->api->get('/api/me/registrations?period=past');
        self::assertSame([], $this->api->members());
        $this->api->get('/api/me/registrations?eventId=nope');
        self::assertStatus(422, $this->api);
        $this->api->as($this->user('RegistrantB'))->get('/api/me/registrations/'.$this->id('registrationA'));
        self::assertStatus(404, $this->api);
    }

    public function testDeletingAnAccountFreesItsSeatsAndErasesItsNames(): void
    {
        $this->actor(Actor::PA_OWNER)->post('/api/me/data-export');
        self::assertStringContainsString('Camille', $this->api->content());
        $this->api->post('/api/me/delete');
        self::assertStatus(204, $this->api);
        self::assertSame(4, $this->seatsTaken());
        self::assertSame(User::DELETED_DISPLAY_NAME, $this->api->dbString('SELECT name FROM registration WHERE id = :id', ['id' => $this->id('registrationA')]));
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM registration_companion WHERE registration_id = :id', ['id' => $this->id('registrationA')]));
    }

    public function testUnconfirmedRequestsAreErasedOnceTheirLinkIsDead(): void
    {
        static::mockTime('+25 hours');
        $result = Services::get(static::getContainer(), RegistrationMaintenance::class)();
        self::assertSame(2, $result['unconfirmed']);
        self::assertSame(1, $this->api->dbInt('SELECT COUNT(*) FROM registration WHERE id = :id', ['id' => $this->id('registrationLinkA')]));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function register(array $body = [], bool $anonymous = false, string $session = 'sessionA'): void
    {
        if ($anonymous) {
            $this->api->anonymous();
        }
        $this->api->post('/api/public/sessions/'.$this->id($session).'/registrations', $body + ['name' => 'Nouvelle Inscription', 'partySize' => 1]);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function link(string $action, string $token, array $body = []): void
    {
        $this->api->anonymous()->post('/api/public/registration-links/'.$action, ['token' => $token] + $body);
    }

    /**
     * @return array<string, mixed> réponse sans les clés JSON-LD
     */
    private function receipt(): array
    {
        return array_filter($this->api->json(), static fn (string $key): bool => !str_starts_with($key, '@'), \ARRAY_FILTER_USE_KEY);
    }

    private function seatsTaken(): int
    {
        return $this->api->dbInt("SELECT COALESCE(SUM(party_size), 0) FROM registration WHERE session_id = :id AND (status = 'confirmed' OR (status = 'pending' AND confirm_before > :now))", ['id' => $this->id('sessionA'), 'now' => $this->world->now()->format('Y-m-d H:i:sP')]);
    }

    private function freeClientAndPendingSeats(): void
    {
        $this->api->client->setServerParameter('REMOTE_ADDR', '203.0.113.'.++$this->clients);
        $this->sql("UPDATE registration SET confirm_before = :past WHERE status = 'pending'", ['past' => $this->world->now()->modify('-1 minute')->format('Y-m-d H:i:sP')]);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function sql(string $sql, array $params): void
    {
        $em = $this->api->em();
        $em->getConnection()->executeStatement($sql, $params);
        $em->clear();
    }
}

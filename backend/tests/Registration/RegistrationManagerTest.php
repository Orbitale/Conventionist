<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Tests\Security\Matrix\Actor;

/**
 * Inscriptions vues par les gestionnaires et les animateurs (INS-08, INS-12, PROP-10, SEC-05,
 * SEC-08, SEC-12, SEC-15).
 */
final class RegistrationManagerTest extends HostingApiTestCase
{
    public function testListsAreFilteredAndNeverCached(): void
    {
        $path = '/api/events/'.$this->id('eventA').'/registrations';
        $this->actor(Actor::GE)->get($path.'?sessionId='.$this->id('sessionA'));
        self::assertStatus(200, $this->api);
        self::assertSame('deny', $this->api->client->getResponse()->headers->get('X-Offline-Cache'));
        // La demande échue ne compte plus : elle n'apparaît pas.
        self::assertEqualsCanonicalizing([$this->id('registrationA'), $this->id('registrationLinkA'), $this->id('registrationPendingA'), $this->id('registrationManualA')], array_column($this->api->members(), 'id'));
        $this->api->get($path.'?search=LINK-valid');
        self::assertSame([$this->id('registrationLinkA')], array_column($this->api->members(), 'id'));
        $this->api->get($path.'?status=cancelled_by_organizer');
        self::assertEqualsCanonicalizing([$this->id('registrationCancelledByOrgA'), $this->id('registrationCancelledByOrgOtherA')], array_column($this->api->members(), 'id'));
        $this->api->get('/api/events/'.$this->id('eventB').'/registrations');
        self::assertStatus(404, $this->api);
    }

    public function testTheHostListHoldsNoContact(): void
    {
        $this->actor(Actor::AN)->get('/api/sessions/'.$this->id('sessionA').'/attendees');
        self::assertCount(4, $this->api->members());
        foreach (['@matrix.test', '+33', 'Camille', 'Dominique'] as $private) {
            self::assertStringNotContainsString($private, $this->api->content());
        }
        // Registre d'une autre association, dans les deux sens.
        $this->api->get('/api/sessions/'.$this->id('sessionHostedB').'/attendees');
        self::assertStatus(404, $this->api);
        $this->api->post('/api/attendees/'.$this->id('registrationB').'/check-in', ['present' => true]);
        self::assertStatus(404, $this->api);
        $this->api->as($this->user('HostB'))->post('/api/attendees/'.$this->id('registrationA').'/check-in', ['present' => true]);
        self::assertStatus(404, $this->api);
    }

    public function testCheckInAndCancellationByTheHost(): void
    {
        $path = '/api/attendees/'.$this->id('registrationA');
        $this->actor(Actor::AN)->post($path.'/check-in', ['present' => true]);
        self::assertTrue($this->api->json()['attended']);
        $this->api->post($path.'/check-in', ['present' => false]);
        self::assertFalse($this->api->json()['attended']);
        $this->api->post($path.'/cancel', ['reason' => 'Table annulée']);
        self::assertStatus(200, $this->api);
        self::assertStringContainsString('Table annulée', (string) $this->emails()[0]->getTextBody());
        $this->api->post($path.'/cancel');
        self::assertConflict($this->api, 'invalid_state');
        $this->api->post($path.'/check-in', ['present' => true]);
        self::assertConflict($this->api, 'invalid_state');
        self::assertContains('registration.registration.cancelled', $this->auditActions('eventA'));
    }

    public function testTheExportNeutralizesFormulasAndIsLogged(): void
    {
        $this->api->em()->getConnection()->update('registration', ['name' => '=HYPERLINK("https://evil.example")'], ['id' => $this->id('registrationA')]);
        $this->api->em()->clear();
        $csv = $this->actor(Actor::GE)->download('/api/events/'.$this->id('eventA').'/exports/registrations', ['Accept' => 'text/csv'])->getContent();
        self::assertStatus(200, $this->api);
        self::assertIsString($csv);
        self::assertStringContainsString("'=HYPERLINK", $csv);
        self::assertStringNotContainsString(',"=HYPERLINK', $csv);
        self::assertStringContainsString("'+33", $csv);
        self::assertStringNotContainsString('registrant-b@', $csv);
        self::assertSame('deny', $this->api->client->getResponse()->headers->get('X-Offline-Cache'));
        self::assertContains('event.registrations.exported', $this->auditActions('eventA'));
    }

    public function testRegistrantsAreGroupedCancelledAndBlocked(): void
    {
        $event = '/api/events/'.$this->id('eventA');
        $owner = $this->user(Actor::PA_OWNER);
        $this->actor(Actor::GE)->get($event.'/registrants?search='.urlencode($owner->getEmail()));
        self::assertSame([[1, 2, false, $owner->getId()->toRfc4122()]], array_map(static fn (array $r): array => [$r['registrationCount'], $r['seatCount'], $r['blocked'], $r['userId']], self::rows($this->api->json()['member'])));

        $this->api->post($event.'/registration-blocks', ['userId' => $owner->getId()->toRfc4122()]);
        self::assertStatus(201, $this->api);
        self::assertArrayNotHasKey('email', $this->api->json());
        $block = $this->api->string('id');
        $this->api->post($event.'/registration-blocks', ['userId' => $owner->getId()->toRfc4122()]);
        self::assertConflict($this->api, 'block_exists');
        self::assertSame($block, $this->api->json()['blockId']);
        $this->api->get($event.'/registrants?search='.urlencode($owner->getEmail()));
        self::assertTrue(self::rows($this->api->json()['member'])[0]['blocked']);

        $this->api->post($event.'/registrants/cancel-all', ['email' => 'LINK-VALID@matrix.test']);
        self::assertSame(1, $this->api->json()['cancelled']);
        $this->api->post($event.'/registrants/cancel-all', ['userId' => $owner->getId()->toRfc4122(), 'reason' => 'Abus']);
        self::assertSame(1, $this->api->json()['cancelled']);
        $this->api->post($event.'/registrants/cancel-all', []);
        self::assertViolation($this->api, 'userId', 'registrant.required');
    }

    /**
     * SEC-07, SEC-22 : désigner un compte non inscrit ici ne dit pas s'il existe.
     */
    public function testAnUnregisteredAccountIsRefusedLikeAnUnknownOne(): void
    {
        $answers = [];
        foreach ([$this->user(Actor::USER)->getId()->toRfc4122(), $this->user('RegistrantB')->getId()->toRfc4122(), '018f0000-0000-7000-8000-000000000000'] as $userId) {
            foreach (['registration-blocks', 'registrants/cancel-all'] as $action) {
                $this->actor(Actor::GE)->post('/api/events/'.$this->id('eventA').'/'.$action, ['userId' => $userId]);
                self::assertViolation($this->api, 'userId', 'registrant.unknown');
                $answers[] = json_encode($this->api->json()['violations'], \JSON_THROW_ON_ERROR);
            }
        }
        self::assertCount(1, array_unique($answers));
        foreach (['registrationBlockB'] as $name) {
            $this->api->delete('/api/registration-blocks/'.$this->id($name));
            self::assertStatus(404, $this->api);
        }
    }
}

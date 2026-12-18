<?php

declare(strict_types=1);

namespace App\Tests\Proposal;

use App\State\Proposal\ManagerDigest;
use App\Tests\Registration\HostingApiTestCase;
use App\Tests\Security\Matrix\Actor;
use App\Tests\Security\Tooling\RateLimits;
use App\Tests\Security\Tooling\Services;

/**
 * Propositions, placement et demandes d'annulation (PROP-04 à PROP-08, PROP-13, NOTIF-03/06/09).
 */
final class ProposalTest extends HostingApiTestCase
{
    public function testAProposalGoesFromSubmissionToTheSchedule(): void
    {
        $this->actor(Actor::USER)->post('/api/events/'.$this->id('eventA').'/proposals', $this->submission());
        self::assertStatus(201, $this->api);
        $proposal = $this->api->json();
        self::assertSame(['submitted', [], true, 1], [$proposal['status'], $proposal['sessions'], $proposal['eventAvailable'], $proposal['version']]);
        $suggestions = self::rows($proposal['suggestions']);
        self::assertCount(2, $suggestions);
        self::assertArrayNotHasKey('conflict', $suggestions[0]);
        $path = self::str($proposal['id']);
        // PROP-08 : une suggestion ne réserve rien.
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM session WHERE time_slot_id = :id', ['id' => $this->id('timeSlotEmptyA')]));

        $this->actor(Actor::GE)->get('/api/proposals/'.$path);
        self::assertSame([false, false], array_column(self::rows($this->api->json()['suggestions']), 'conflict'));
        $this->api->post('/api/proposals/'.$path.'/shortlist', ['version' => 1, 'message' => 'Bravo']);
        self::assertStatus(200, $this->api);
        $mail = $this->emails()[0];
        self::assertSame($this->user(Actor::USER)->getEmail(), $mail->getTo()[0]->getAddress());
        self::assertStringContainsString('Bravo', (string) $mail->getTextBody());

        $this->api->post('/api/proposals/'.$path.'/place', ['version' => 2, 'timeSlotId' => $this->id('timeSlotEmptyA')]);
        self::assertStatus(201, $this->api);
        $session = $this->api->json();
        self::assertSame(['Partie découverte', 'registration', false, $path], [$session['title'], $session['access'], $session['registrationsOpen'], $session['proposalId']]);
        self::assertSame([$this->user(Actor::USER)->getDisplayName()], $session['hosts']);

        // Placer de nouveau, sur un créneau créé pour l'occasion (PROP-07).
        $this->api->post('/api/proposals/'.$path.'/place', ['version' => 3, 'newSlot' => ['locationId' => $this->id('locationRoomA'), 'startsAt' => $this->at('+1 hour'), 'endsAt' => $this->at('+2 hours')]]);
        self::assertStatus(201, $this->api);
        $second = $this->api->json();
        $this->api->get('/api/proposals/'.$path);
        self::assertSame('placed', $this->api->json()['status']);
        self::assertCount(2, self::rows($this->api->json()['sessions']));

        // Toutes ses séances annulées : la proposition redevient « retenue ».
        foreach ([$session, $second] as $index => $placed) {
            $this->api->post('/api/sessions/'.self::str($placed['id']).'/cancel', ['version' => $placed['version']]);
            self::assertStatus(200, $this->api);
            $this->api->get('/api/proposals/'.$path);
            self::assertSame(0 === $index ? 'placed' : 'shortlisted', $this->api->json()['status']);
        }
        self::assertContains('proposal.proposal.placed', $this->auditActions('eventA'));
    }

    public function testSuggestionsAreCheckedWithoutRevealingTheSchedule(): void
    {
        $path = '/api/events/'.$this->id('eventA').'/proposals';
        $this->actor(Actor::USER);
        // Créneau pourvu, d'un autre évènement ou inconnu : même réponse (SEC-07, SEC-25).
        foreach ([$this->id('timeSlotA'), $this->id('timeSlotEmptyB'), '018f0000-0000-7000-8000-000000000000'] as $slot) {
            $this->api->post($path, ['suggestions' => [['timeSlotId' => $slot]]] + $this->submission());
            self::assertViolation($this->api, 'suggestions[0].timeSlotId', 'time_slot.unknown');
        }
        $this->api->post($path, ['suggestions' => [['startsAt' => $this->at('-2 hours'), 'endsAt' => $this->at('+1 hour')]]] + $this->submission());
        self::assertViolation($this->api, 'suggestions[0].startsAt', 'slot.outside_event');
        $this->api->post($path, ['suggestions' => [['startsAt' => $this->at('+1 hour'), 'endsAt' => $this->at('+2 hours'), 'locationId' => $this->id('locationRoomB')]]] + $this->submission());
        self::assertViolation($this->api, 'suggestions[0].locationId', 'location.unknown');
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM activity_host WHERE user_id = :u', ['u' => $this->user(Actor::USER)->getId()->toRfc4122()]));
    }

    public function testOneProposalPerActivityAndFiveActivePerEvent(): void
    {
        $path = '/api/events/'.$this->id('eventA').'/proposals';
        $this->actor(Actor::AN)->post($path, ['activityId' => $this->id('activityA'), 'desiredSessionCount' => 1]);
        self::assertConflict($this->api, 'proposal_exists');
        self::assertSame($this->id('proposalA'), $this->api->json()['proposalId']);
        $this->api->post($path, ['desiredSessionCount' => 1]);
        self::assertViolation($this->api, 'activityId', 'activity.required');

        $this->actor(Actor::USER);
        for ($i = 0; $i < 5; ++$i) {
            $this->api->post($path, $this->submission());
            self::assertStatus(201, $this->api);
        }
        $this->api->post($path, $this->submission());
        self::assertConflict($this->api, 'proposal_limit');
    }

    public function testProposableSlotsAreTheEmptyProposableOnes(): void
    {
        $this->actor(Actor::USER)->get('/api/events/'.$this->id('eventA').'/proposable-slots');
        self::assertStatus(200, $this->api);
        self::assertSame([$this->id('timeSlotEmptyA')], array_column($this->api->members(), 'id'));
    }

    /**
     * PROP-04 : avant la publication du programme, un compte peut déjà souhaiter tout emplacement actif
     * du lieu, et seulement ceux-là ; plus rien une fois les propositions closes.
     */
    public function testProposableLocationsAreTheActiveOnesEvenBeforeTheSchedule(): void
    {
        $uri = '/api/events/'.$this->id('eventA').'/proposable-locations';
        $connection = $this->api->em()->getConnection();
        $connection->executeStatement('UPDATE event SET schedule_published = false WHERE id = :id', ['id' => $this->id('eventA')]);
        $connection->executeStatement('UPDATE location SET active = false WHERE id = :id', ['id' => $this->id('locationUnplacedA')]);
        $this->api->em()->clear();

        $this->actor(Actor::USER)->get($uri);
        self::assertStatus(200, $this->api);
        $ids = array_column($this->api->members(), 'id');
        self::assertContains($this->id('locationRoomA'), $ids);
        self::assertNotContains($this->id('locationUnplacedA'), $ids);
        self::assertNotContains($this->id('locationRoomB'), $ids);
        // Chacun d'eux est accepté dans une suggestion.
        $this->api->post('/api/events/'.$this->id('eventA').'/proposals', ['suggestions' => array_map(fn (mixed $id): array => ['startsAt' => $this->at('+1 hour'), 'endsAt' => $this->at('+2 hours'), 'locationId' => $id], \array_slice($ids, 0, 10))] + $this->submission());
        self::assertStatus(201, $this->api);

        $this->api->anonymous()->get($uri);
        self::assertStatus(401, $this->api);

        $connection->executeStatement('UPDATE event SET proposals_open = false WHERE id = :id', ['id' => $this->id('eventA')]);
        $this->api->em()->clear();
        $this->actor(Actor::USER)->get($uri);
        self::assertStatus(404, $this->api);
    }

    /**
     * PROP-04, EVT-14, SEC-25 : sans compte, rien tant que le programme n'est pas publié, ni une fois
     * les propositions closes ; avec un compte, les créneaux restent proposés avant la publication.
     */
    public function testPublicProposableSlotsNeedAPublishedScheduleAndOpenProposals(): void
    {
        $uri = '/api/public/events/festival-a/proposable-slots';
        $this->api->anonymous()->get($uri);
        self::assertStatus(200, $this->api);
        self::assertSame([$this->id('timeSlotEmptyA')], array_column($this->api->members(), 'id'));

        $connection = $this->api->em()->getConnection();
        $connection->executeStatement('UPDATE event SET schedule_published = false WHERE id = :id', ['id' => $this->id('eventA')]);
        $this->api->em()->clear();
        $this->api->anonymous()->get($uri);
        self::assertStatus(404, $this->api);
        $this->actor(Actor::USER)->get('/api/events/'.$this->id('eventA').'/proposable-slots');
        self::assertStatus(200, $this->api);

        $connection->executeStatement('UPDATE event SET schedule_published = true, proposals_open = false WHERE id = :id', ['id' => $this->id('eventA')]);
        $this->api->em()->clear();
        $this->api->anonymous()->get($uri);
        self::assertStatus(404, $this->api);
    }

    public function testPlacingChecksTheSlot(): void
    {
        $path = '/api/proposals/'.$this->id('proposalA').'/place';
        $this->actor(Actor::GE)->post($path, ['version' => 1, 'timeSlotId' => $this->id('timeSlotEmptyB')]);
        self::assertViolation($this->api, 'timeSlotId', 'time_slot.unknown');
        $this->api->post($path, ['version' => 1]);
        self::assertViolation($this->api, 'timeSlotId', 'time_slot.required');
        $this->api->post($path, ['version' => 1, 'timeSlotId' => $this->id('timeSlotA')]);
        self::assertConflict($this->api, 'slot_filled');
        $this->api->post($path, ['version' => 1, 'newSlot' => ['locationId' => $this->id('locationRoomA'), 'startsAt' => $this->at('+3 hours'), 'endsAt' => $this->at('+5 hours')]]);
        self::assertConflict($this->api, 'slot_overlap');
        $this->api->post($path, ['version' => 1, 'newSlot' => ['locationId' => $this->id('locationRoomB'), 'startsAt' => $this->at('+1 hour'), 'endsAt' => $this->at('+2 hours')]]);
        self::assertStatus(422, $this->api);
        self::assertSame('newSlot.locationId', self::rows($this->api->json()['violations'])[0]['propertyPath']);
        // Association B.
        $this->api->post('/api/proposals/'.$this->id('proposalB').'/place', ['version' => 1, 'timeSlotId' => $this->id('timeSlotEmptyB')]);
        self::assertStatus(404, $this->api);
        $this->api->get('/api/me/proposals/'.$this->id('proposalB'));
        self::assertStatus(404, $this->api);
    }

    public function testUpdatingTheSuggestionsAloneMakesTheVersionAdvance(): void
    {
        $path = '/api/me/proposals/'.$this->id('proposalPendingA');
        $body = ['version' => 1, 'desiredSessionCount' => 1, 'message' => 'Disponible tout le week-end', 'suggestions' => [['timeSlotId' => $this->id('timeSlotEmptyA')]]];
        $this->actor(Actor::AN_PENDING)->put($path, $body);
        self::assertStatus(200, $this->api);
        self::assertSame(2, $this->api->json()['version']);
        $this->api->put($path, $body);
        self::assertConflict($this->api, 'stale_object');
    }

    public function testACancellationRequestIsDecidedByTheOrganizers(): void
    {
        $request = $this->id('cancellationRequestA');
        $this->actor(Actor::GE)->post('/api/session-cancellation-requests/'.$this->id('cancellationRequestB').'/accept');
        self::assertStatus(404, $this->api);
        $this->api->post('/api/session-cancellation-requests/'.$request.'/accept', ['deleteSlot' => true, 'message' => 'Merci de nous avoir prévenus']);
        self::assertStatus(200, $this->api);
        self::assertSame('accepted', $this->api->json()['status']);

        $session = ['id' => $this->id('sessionA')];
        self::assertSame('cancelled', $this->api->dbString('SELECT status FROM session WHERE id = :id', $session));
        // Le motif de l'animateur est privé : il ne devient pas le motif public.
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM session WHERE id = :id AND cancellation_reason IS NOT NULL', $session));
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM time_slot WHERE id = :id', ['id' => $this->id('timeSlotA')]));
        self::assertSame(0, $this->api->dbInt("SELECT COUNT(*) FROM registration WHERE session_id = :id AND status IN ('confirmed', 'pending')", $session));
        $bodies = implode("\n", array_map(static fn ($mail): string => $mail->getTo()[0]->getAddress().' '.$mail->getTextBody(), $this->emails()));
        self::assertStringContainsString('Merci de nous avoir prévenus', $bodies);
        self::assertStringNotContainsString('Empêchement', $bodies);

        $this->api->post('/api/session-cancellation-requests/'.$request.'/decline');
        self::assertConflict($this->api, 'invalid_state');
    }

    public function testManagersGetOneDigestPerHour(): void
    {
        RateLimits::enable(static::getContainer(), 'manager_digest_event');
        $digest = Services::get(static::getContainer(), ManagerDigest::class);
        $this->actor(Actor::USER)->post('/api/events/'.$this->id('eventA').'/proposals', $this->submission());
        self::assertStatus(201, $this->api);

        self::assertSame(1, $digest->send());
        $mails = array_values(array_filter($this->emails(), fn ($mail): bool => $this->user(Actor::GE)->getEmail() === $mail->getTo()[0]->getAddress()));
        self::assertCount(1, $mails);
        self::assertStringContainsString('Nouvelles propositions d\'activité : 1', (string) $mails[0]->getTextBody());
        self::assertStringNotContainsString('Partie découverte', (string) $mails[0]->getTextBody());
        self::assertSame(0, $digest->send());
    }

    /**
     * @return array<string, mixed>
     */
    private function submission(): array
    {
        return [
            'newActivity' => ['name' => 'Partie découverte', 'type' => 'board_game'],
            'desiredSessionCount' => 1,
            'suggestions' => [['timeSlotId' => $this->id('timeSlotEmptyA')], ['startsAt' => $this->at('+1 hour'), 'endsAt' => $this->at('+2 hours'), 'locationId' => $this->id('locationRoomA')]],
            'message' => 'Volontiers',
        ];
    }
}

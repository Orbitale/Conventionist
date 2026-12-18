<?php

declare(strict_types=1);

namespace App\Tests\Event;

use App\Account\Deletion\AccountDeletion;
use App\Entity\Activity;
use App\Entity\Enum\ActivityType;
use App\Entity\Enum\AssignmentOrigin;
use App\Entity\Enum\ProposalStatus;
use App\Entity\Event;
use App\Entity\EventManager;
use App\Entity\Location;
use App\Entity\Proposal;
use App\Entity\Session;
use App\Entity\SessionHost;
use App\Entity\ShiftAssignment;
use App\Entity\TimeSlot;
use App\Entity\Volunteer;
use App\Entity\VolunteerPost;
use App\Entity\VolunteerShift;
use App\Tests\Security\Matrix\Actor;
use App\Tests\Security\Tooling\Services;
use Symfony\Component\Mime\Email;

/**
 * Évènements : création, informations, publications, archivage, suppression, dates, plans
 * affichés, gestionnaires, tableau de bord et alertes, anonymisation (EVT-01 à EVT-15).
 */
final class EventTest extends EventApiTestCase
{
    public function testCreateMakesADraftManagedByItsAuthor(): void
    {
        $this->actor(Actor::AD_GL)->post('/api/events', [
            'name' => 'Festival d\'Été 2028',
            'venueId' => $this->id('venueA'),
            'startsAt' => '2028-07-01T10:00:00+02:00',
            'endsAt' => '2028-07-02T18:00:00+02:00',
            'timezone' => 'Europe/Paris',
            'description' => '<p>Bienvenue <script>alert(1)</script><a href="javascript:alert(2)">ici</a></p>',
            'registrationsOpen' => true,
        ]);
        self::assertStatus(201, $this->api);
        $event = $this->api->json();
        self::assertSame(['draft', false, 'festival-d-ete-2028', 1, true, false], [$event['status'], $event['schedulePublished'], $event['slug'], $event['version'], $event['registrationsOpen'], $event['proposalsOpen']]);
        self::assertSame('2028-07-01T10:00:00+02:00', $event['startsAt']);
        self::assertStringNotContainsString('script', self::str($event['description']));
        self::assertStringNotContainsString('javascript', self::str($event['description']));

        // L'auteur en est le gestionnaire : il le relit et le retrouve dans « Mes évènements ».
        $this->api->get('/api/events/'.self::str($event['id']).'/managers');
        self::assertSame([$this->user(Actor::AD_GL)->getId()->toRfc4122()], array_column($this->api->members(), 'userId'));
        $this->api->get('/api/events?scope=draft');
        self::assertContains($event['id'], array_column($this->api->members(), 'id'));
        self::assertContains('event.event.created', $this->api->em()->getConnection()->fetchFirstColumn('SELECT action FROM audit_log WHERE scope_id = :id', ['id' => $event['id']]));
    }

    public function testCreateFollowsRol03(): void
    {
        $body = ['name' => 'Édition', 'venueId' => $this->id('venueA'), 'startsAt' => '2028-07-01T10:00:00+02:00', 'endsAt' => '2028-07-02T18:00:00+02:00', 'timezone' => 'Europe/Paris'];

        // Administrateur sans lien avec le lieu : le lieu « n'existe pas ».
        $this->actor(Actor::AD)->post('/api/events', $body);
        self::assertStatus(404, $this->api);
        // Gestionnaire du lieu ou organisateur autorisé, mais pas administrateur : interdit.
        $this->actor(Actor::GL)->post('/api/events', $body);
        self::assertStatus(403, $this->api);
        $this->actor(Actor::ORGANIZER)->post('/api/events', $body);
        self::assertStatus(403, $this->api);
        // Administrateur du lieu A visant le lieu B : 404, même réponse qu'un lieu inconnu.
        $this->actor(Actor::AD_GL)->post('/api/events', ['venueId' => $this->id('venueB')] + $body);
        self::assertStatus(404, $this->api);
        $this->actor(Actor::AD_GL)->post('/api/events', ['venueId' => '018f0000-0000-7000-8000-000000000000'] + $body);
        self::assertStatus(404, $this->api);

        $this->actor(Actor::AD_GL)->post('/api/events', ['endsAt' => $body['startsAt']] + $body);
        self::assertViolation($this->api, 'endsAt', 'range.invalid');
        $this->actor(Actor::AD_GL)->post('/api/events', ['timezone' => 'Mars/Olympus'] + $body);
        self::assertStatus(422, $this->api);
    }

    public function testUpdateChecksVersionCoverAndSlug(): void
    {
        $uri = '/api/events/'.$this->id('eventA');
        $body = ['name' => 'Festival A', 'slug' => 'festival-a', 'description' => '<p>Le <em>festival</em><img src=x onerror=alert(1)></p>', 'version' => 1];

        $this->actor()->put($uri, ['version' => 7] + $body);
        self::assertConflict($this->api, 'stale_object');
        self::assertSame(1, $this->api->json()['currentVersion']);

        // SEC-07 : la couverture d'un autre évènement, ou un fond de plan, n'est pas admise.
        $this->actor()->put($uri, ['coverId' => $this->id('eventCoverA2')] + $body);
        self::assertViolation($this->api, 'coverId', 'file.unknown');
        $this->actor()->put($uri, ['coverId' => $this->id('mapImageA')] + $body);
        self::assertViolation($this->api, 'coverId', 'file.unknown');

        // EVT-04 : sur un évènement publié, une adresse déjà réservée est refusée.
        $this->actor()->put($uri, ['slug' => 'festival-a-off'] + $body);
        self::assertConflict($this->api, 'slug_taken');

        $this->actor()->put($uri, ['slug' => 'festival-a-2027', 'coverId' => $this->id('eventCoverA')] + $body);
        self::assertStatus(200, $this->api);
        $event = $this->api->json();
        self::assertSame(['festival-a-2027', 2, $this->id('eventCoverA')], [$event['slug'], $event['version'], $event['coverId']]);
        self::assertStringNotContainsString('onerror', self::str($event['description']));
        // Champs facultatifs absents du corps : vidés.
        self::assertArrayNotHasKey('ticketingUrl', $event);
        self::assertArrayNotHasKey('contactEmail', $event);

        $this->api->anonymous()->get('/api/public/events/festival-a');
        self::assertStatus(404, $this->api);
        $this->api->anonymous()->get('/api/public/events/festival-a-2027');
        self::assertStatus(200, $this->api);
    }

    public function testADraftNeverFailsOnSlugButPublicationDoes(): void
    {
        $uri = '/api/events/'.$this->id('eventA2');

        // En brouillon : la même adresse qu'un évènement publié est acceptée (SEC-25).
        $this->actor(Actor::GE_OTHER)->put($uri, ['name' => 'Rencontres A', 'slug' => 'festival-a', 'description' => '<p>Rencontres</p>', 'version' => 1]);
        self::assertStatus(200, $this->api);

        $this->api->get($uri.'/publication-checklist');
        $items = array_column(self::rows($this->api->json()['eventItems']), 'ok', 'code');
        self::assertSame(['venue_set' => true, 'dates_consistent' => true, 'description_set' => true, 'slug_available' => false], $items);

        $this->api->post($uri.'/publish', ['version' => 2]);
        self::assertConflict($this->api, 'slug_taken');

        // Sans description : la liste de contrôle est incomplète.
        $this->api->put($uri, ['name' => 'Rencontres A', 'slug' => 'rencontres-a', 'version' => 2]);
        self::assertStatus(200, $this->api);
        $this->api->post($uri.'/publish', ['version' => 3]);
        self::assertConflict($this->api, 'checklist_incomplete');
        self::assertSame(['description_set'], $this->api->json()['missing']);

        $this->api->put($uri, ['name' => 'Rencontres A', 'slug' => 'rencontres-a', 'description' => '<p>Rencontres</p>', 'version' => 3]);
        $this->api->post($uri.'/publish', ['version' => 4]);
        self::assertStatus(200, $this->api);
        self::assertSame('published', $this->api->json()['status']);
        $this->api->post($uri.'/publish', ['version' => 5]);
        self::assertConflict($this->api, 'invalid_state');

        $this->api->anonymous()->get('/api/public/events/rencontres-a');
        self::assertStatus(200, $this->api);
        self::assertSame(['event.event.published'], $this->auditActions('eventA2'));
    }

    public function testUnpublishAsksConfirmationAndHidesTheEvent(): void
    {
        $uri = '/api/events/'.$this->id('eventA');

        $this->actor()->post($uri.'/unpublish', ['version' => 1]);
        self::assertConflict($this->api, 'confirmation_required');
        self::assertSame([2, 3], [$this->api->json()['registrationCount'], $this->api->json()['volunteerCount']]);

        $this->actor()->post($uri.'/unpublish', ['version' => 1, 'confirm' => true]);
        self::assertStatus(200, $this->api);
        self::assertSame('draft', $this->api->json()['status']);

        // Invisible du public, gestionnaires compris ; l'aperçu reste lisible par ses gestionnaires.
        $this->api->get('/api/public/events/festival-a');
        self::assertStatus(404, $this->api);
        $this->api->get($uri.'/preview');
        self::assertStatus(200, $this->api);
        $this->api->anonymous()->get('/api/public/events');
        self::assertNotContains('festival-a', array_column($this->api->members(), 'slug'));

        // Les intéressés gardent nom et dates : « évènement indisponible ».
        $this->actor(Actor::PA_OWNER)->get($uri.'/context');
        self::assertStatus(200, $this->api);
        self::assertSame([false, ['attendee'], 'draft'], [$this->api->json()['available'], $this->api->json()['roles'], $this->api->json()['status']]);
        self::assertSame(2, $this->api->dbInt('SELECT COUNT(*) FROM registration r JOIN session s ON s.id = r.session_id WHERE s.event_id = :id AND r.status = :status', ['id' => $this->id('eventA'), 'status' => 'confirmed']));
    }

    public function testScheduleIsPublishedSeparately(): void
    {
        $unscheduled = '/api/events/'.$this->id('eventUnscheduledA');

        // Programme non publié : la page existe, aucune séance n'est exposée.
        $this->api->anonymous()->get('/api/public/events/festival-a-off');
        self::assertStatus(200, $this->api);
        self::assertFalse($this->api->json()['schedulePublished']);
        $this->api->get('/api/public/events/festival-a-off/sessions?day=2027-03-30');
        self::assertStatus(404, $this->api);
        $this->api->get('/api/public/sessions/'.$this->id('sessionUnscheduledA'));
        self::assertStatus(404, $this->api);

        $this->actor()->post($unscheduled.'/publish-schedule', ['version' => 1]);
        self::assertStatus(200, $this->api);
        self::assertTrue($this->api->json()['schedulePublished']);
        $this->api->anonymous()->get('/api/public/sessions/'.$this->id('sessionUnscheduledA'));
        self::assertStatus(200, $this->api);
        $this->actor()->post($unscheduled.'/publish-schedule', ['version' => 2]);
        self::assertConflict($this->api, 'invalid_state');

        // Sans séance visible : liste de contrôle incomplète.
        $this->actor(Actor::GE_OTHER)->post('/api/events/'.$this->id('eventA2').'/publish-schedule', ['version' => 1]);
        self::assertConflict($this->api, 'checklist_incomplete');
        self::assertSame(['visible_session'], $this->api->json()['missing']);

        // Dépublier un programme qui a des inscriptions demande confirmation ; elles sont conservées.
        $this->actor()->post('/api/events/'.$this->id('eventA').'/unpublish-schedule', ['version' => 1]);
        self::assertConflict($this->api, 'confirmation_required');
        self::assertSame(2, $this->api->json()['registrationCount']);
        $this->actor()->post('/api/events/'.$this->id('eventA').'/unpublish-schedule', ['version' => 1, 'confirm' => true]);
        self::assertStatus(200, $this->api);
        $this->api->anonymous()->get('/api/public/sessions/'.$this->id('sessionA'));
        self::assertStatus(404, $this->api);
        self::assertSame(['event.schedule.unpublished'], $this->auditActions('eventA'));
    }

    public function testAnArchivedEventIsReadOnlyUntilUnarchived(): void
    {
        $uri = '/api/events/'.$this->id('eventA');

        $this->actor()->post($uri.'/archive', ['version' => 1]);
        self::assertStatus(200, $this->api);
        self::assertSame('archived', $this->api->json()['status']);

        // Lectures : oui. Écritures : 404 pour tous, super-administrateur compris.
        $this->api->get($uri);
        self::assertStatus(200, $this->api);
        $this->api->get($uri.'/sessions');
        self::assertStatus(200, $this->api);
        foreach ([Actor::GE, Actor::SA] as $actor) {
            $this->actor($actor)->put($uri.'/settings', ['proposalsOpen' => false, 'registrationsOpen' => false, 'volunteerApplicationsOpen' => false, 'hostsManageRegistrations' => true, 'accountRequiredForRegistration' => false, 'version' => 2]);
            self::assertStatus(404, $this->api);
            $this->actor($actor)->post('/api/sessions/'.$this->id('sessionA').'/cancel', ['version' => 1]);
            self::assertStatus(404, $this->api);
            $this->actor($actor)->delete('/api/time-slots/'.$this->id('timeSlotEmptyA'));
            self::assertStatus(404, $this->api);
        }
        $this->api->anonymous()->get('/api/public/events/festival-a');
        self::assertStatus(404, $this->api);
        $this->actor()->get('/api/events?scope=archived');
        self::assertContains($this->id('eventA'), array_column($this->api->members(), 'id'));
        // Les intéressés lisent toujours nom et dates.
        $this->actor(Actor::BE_PENDING)->get($uri.'/context');
        self::assertStatus(200, $this->api);
        self::assertSame(['volunteer'], $this->api->json()['roles']);

        $this->actor()->post($uri.'/unarchive', ['version' => 2]);
        self::assertStatus(200, $this->api);
        self::assertSame('draft', $this->api->json()['status'], 'Un évènement désarchivé revient en brouillon.');
        $this->actor()->post($uri.'/unarchive', ['version' => 3]);
        self::assertConflict($this->api, 'invalid_state');
        self::assertSame(['event.event.archived', 'event.event.unarchived'], $this->auditActions('eventA'));
    }

    public function testAnInvitationIsNotAcceptedOnAnArchivedEvent(): void
    {
        $guest = $this->api->createUser('invitee@matrix.test');
        foreach (['event_manager' => $this->id('eventA'), 'guest_host' => $this->id('organizationActivityA')] as $type => $target) {
            $this->actor()->post('/api/invitations', ['type' => $type, 'targetId' => $target, 'email' => 'invitee@matrix.test']);
            self::assertStatus(202, $this->api);
        }
        $this->actor()->post('/api/events/'.$this->id('eventA').'/archive', ['version' => 1]);
        self::assertStatus(200, $this->api);

        $this->api->as($guest)->get('/api/me/invitations');
        $invitations = $this->api->members();
        self::assertCount(2, $invitations);
        foreach ($invitations as $invitation) {
            $this->api->as($guest)->post('/api/me/invitations/'.self::str($invitation['id']).'/accept');
            self::assertConflict($this->api, 'invalid_state');
        }
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM event_manager WHERE user_id = :id', ['id' => $guest->getId()->toRfc4122()]));
    }

    public function testDeleteOnlyAnEmptyDraft(): void
    {
        $this->actor()->delete('/api/events/'.$this->id('eventA'));
        self::assertConflict($this->api, 'has_dependents');
        self::assertSame(['not_draft', 'registrations', 'volunteers', 'proposals'], array_column(self::rows($this->api->json()['blockers']), 'code'));

        $draft = $this->id('eventA2');
        $cover = $this->id('eventCoverA2');
        $this->actor(Actor::GE_OTHER)->delete('/api/events/'.$draft);
        self::assertStatus(204, $this->api);
        $this->api->em()->clear();
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM event WHERE id = :id', ['id' => $draft]));
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM event_manager WHERE event_id = :id', ['id' => $draft]));
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM stored_file WHERE id = :id', ['id' => $cover]));
        $this->actor(Actor::GE_OTHER)->get('/api/events/'.$draft);
        self::assertStatus(404, $this->api);
    }

    public function testDeletingADraftTakesItsScheduleButNeverAProposal(): void
    {
        $em = $this->api->em();
        $draft = $this->object('eventA2', Event::class);
        $activity = new Activity('Concert du brouillon', ActivityType::Concert, $this->world->now());
        $activity->organizerEvent = $draft;
        $slot = new TimeSlot($draft, $this->object('locationRoomA', Location::class), $draft->startsAt, $draft->startsAt->modify('+1 hour'));
        $session = new Session($draft, $activity, $activity->name, $activity->type, $slot->startsAt, $slot->endsAt, $slot->location, $this->world->now());
        $session->timeSlot = $slot;
        // RT-03 : même retirée, une proposition reste l'objet de son auteur.
        $proposal = new Proposal($this->object('activityA', Activity::class), $draft, $this->world->now());
        $proposal->status = ProposalStatus::Withdrawn;
        foreach ([$activity, $slot, $session, $proposal] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $proposalId = $proposal->id->toRfc4122();
        $id = $this->id('eventA2');

        $this->actor(Actor::GE_OTHER)->delete('/api/events/'.$id);
        self::assertConflict($this->api, 'has_dependents');
        self::assertSame(['proposals'], array_column(self::rows($this->api->json()['blockers']), 'code'));
        self::assertSame(1, $this->api->dbInt('SELECT COUNT(*) FROM time_slot WHERE event_id = :id', ['id' => $id]));

        $em->getConnection()->executeStatement('DELETE FROM proposal WHERE id = :id', ['id' => $proposalId]);
        $em->clear();
        $this->actor(Actor::GE_OTHER)->delete('/api/events/'.$id);
        self::assertStatus(204, $this->api);
        foreach (['time_slot' => 'event_id', 'session' => 'event_id', 'activity' => 'organizer_event_id'] as $table => $column) {
            self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM '.$table.' WHERE '.$column.' = :id', ['id' => $id]), $table);
        }
    }

    public function testRescheduleRefusesSlotsOutOfRangeAndLockedTimezone(): void
    {
        $uri = '/api/events/'.$this->id('eventA').'/reschedule';
        $same = ['startsAt' => $this->at('+0 hours'), 'endsAt' => $this->at('+2 days'), 'timezone' => 'Europe/Paris', 'version' => 1];

        // Aperçu : rien n'est écrit.
        $this->actor()->post($uri.'?dryRun=true', ['endsAt' => $this->at('+3 days')] + $same);
        self::assertStatus(200, $this->api);
        self::assertSame([false, []], [$this->api->json()['applied'], $this->api->json()['shiftWarnings']]);
        self::assertSame(1, $this->api->dbInt('SELECT version FROM event WHERE id = :id', ['id' => $this->id('eventA')]));

        // Le programme du jour 1 commence à 14 h : débuter à 15 h le laisserait dehors.
        $this->actor()->post($uri, ['startsAt' => $this->at('+3 hours')] + $same);
        self::assertConflict($this->api, 'slots_out_of_range');
        self::assertGreaterThanOrEqual(1, $this->api->json()['count']);
        self::assertSame(['id', 'locationId', 'startsAt', 'endsAt'], array_keys(self::rows($this->api->json()['slots'])[0]));

        // EVT-04 : fuseau verrouillé une fois publié.
        $this->actor()->post($uri, ['timezone' => 'America/Toronto'] + $same);
        self::assertConflict($this->api, 'timezone_locked');

        $this->actor()->post($uri, ['endsAt' => $this->at('+2 days')] + $same + ['x' => 1]);
        self::assertStatus(400, $this->api);
        $this->actor()->post($uri, ['endsAt' => $this->at('+0 hours')] + $same);
        self::assertViolation($this->api, 'endsAt', 'range.invalid');

        $this->actor()->post($uri, ['endsAt' => $this->at('+4 days')] + $same);
        self::assertStatus(200, $this->api);
        self::assertTrue($this->api->json()['applied']);
        $this->api->get('/api/events/'.$this->id('eventA'));
        self::assertSame($this->at('+4 days'), $this->api->json()['endsAt']);
    }

    public function testChangingTheTimezoneOfADraftKeepsLocalHours(): void
    {
        $em = $this->api->em();
        /** @var Event $draft */
        $draft = $this->world->get('eventA2');
        $slot = new TimeSlot($draft, $this->object('locationRoomA', Location::class), $draft->startsAt->modify('+1 hour'), $draft->startsAt->modify('+2 hours'));
        $em->persist($slot);
        $em->flush();
        $slotId = $slot->id->toRfc4122();
        $localBefore = $slot->startsAt->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d H:i');
        $toronto = new \DateTimeZone('America/Toronto');
        $localStart = $draft->startsAt->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d H:i');
        $startsAt = new \DateTimeImmutable($draft->startsAt->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d H:i:s'), $toronto);

        $this->actor(Actor::GE_OTHER)->post('/api/events/'.$this->id('eventA2').'/reschedule', ['startsAt' => $startsAt->format(\DATE_ATOM), 'endsAt' => $startsAt->modify('+1 day')->format(\DATE_ATOM), 'timezone' => 'America/Toronto', 'version' => 1]);
        self::assertStatus(200, $this->api);

        $em->clear();
        $moved = $em->find(TimeSlot::class, $slotId);
        self::assertNotNull($moved);
        self::assertSame($localBefore, $moved->startsAt->setTimezone($toronto)->format('Y-m-d H:i'), 'Même heure locale dans le nouveau fuseau.');
        $this->api->get('/api/events/'.$this->id('eventA2'));
        self::assertSame('America/Toronto', $this->api->json()['timezone']);
        // Les dates limites gardent elles aussi leur heure locale (elles valaient le début de l'évènement).
        self::assertSame($localStart, $this->api->dbString("SELECT to_char(proposals_deadline AT TIME ZONE 'America/Toronto', 'YYYY-MM-DD HH24:MI') FROM event WHERE id = :id", ['id' => $this->id('eventA2')]));
        self::assertStringEndsWith('-04:00', self::str($this->api->json()['startsAt']));
    }

    public function testChangeVenueIsRefusedWhileTheScheduleIsAttached(): void
    {
        $this->actor(Actor::SA)->post('/api/events/'.$this->id('eventA').'/change-venue', ['venueId' => $this->id('venueB'), 'version' => 1]);
        self::assertConflict($this->api, 'has_dependents');
        self::assertSame(['time_slots', 'displayed_maps'], array_column(self::rows($this->api->json()['blockers']), 'code'));

        // Gestionnaire de l'évènement sans droit sur le lieu cible : 404, même avec une charge invalide.
        $this->actor(Actor::GE_OTHER)->post('/api/events/'.$this->id('eventA2').'/change-venue', ['venueId' => $this->id('venueB'), 'version' => 99, 'x' => 1]);
        self::assertStatus(404, $this->api);

        $this->actor(Actor::SA)->post('/api/events/'.$this->id('eventA2').'/change-venue', ['venueId' => $this->id('venueB'), 'version' => 1]);
        self::assertStatus(200, $this->api);
        self::assertSame($this->id('venueB'), $this->api->json()['venueId']);
    }

    public function testDisplayedMapsAreOrderedPublishedMapsOfTheVenue(): void
    {
        $uri = '/api/events/'.$this->id('eventA').'/displayed-maps';

        $this->actor()->get($uri);
        self::assertSame([[$this->id('mapA')], 1], [$this->api->json()['mapIds'], $this->api->json()['version']]);

        $this->api->put($uri, ['mapIds' => [$this->id('mapPublishedUnusedA'), $this->id('mapA')], 'version' => 1]);
        self::assertStatus(200, $this->api);
        self::assertSame([[$this->id('mapPublishedUnusedA'), $this->id('mapA')], 2], [$this->api->json()['mapIds'], $this->api->json()['version']]);

        // SEC-07 : plan brouillon, plan d'un autre lieu, doublon — jamais acceptés.
        foreach ([[$this->id('mapDraftA')], [$this->id('mapA'), $this->id('mapB')], [$this->id('mapA'), $this->id('mapA')]] as $mapIds) {
            $this->api->put($uri, ['mapIds' => $mapIds, 'version' => 2]);
            self::assertStatus(422, $this->api);
        }
        $this->api->put($uri, ['mapIds' => [], 'version' => 1]);
        self::assertConflict($this->api, 'stale_object');

        $this->api->put($uri, ['mapIds' => [], 'version' => 2]);
        self::assertStatus(200, $this->api);
        self::assertSame([], $this->api->json()['mapIds']);
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM event_map WHERE event_id = :id', ['id' => $this->id('eventA')]));
    }

    public function testManagersAreInvitedListedAndRemoved(): void
    {
        $event = $this->id('eventA');
        $guest = $this->api->createUser('nouvelle-gestionnaire@matrix.test', displayName: 'Nouvelle gestionnaire');

        $this->actor()->post('/api/invitations', ['type' => 'event_manager', 'targetId' => $event, 'email' => 'nouvelle-gestionnaire@matrix.test']);
        self::assertStatus(202, $this->api);
        // Le droit n'existe qu'après acceptation (ROL-04).
        $this->api->as($guest)->get('/api/events/'.$event);
        self::assertStatus(404, $this->api);
        $this->api->as($guest)->get('/api/me/invitations');
        $invitation = $this->api->members()[0];
        self::assertSame('event_manager', $invitation['type']);
        $this->api->as($guest)->post('/api/me/invitations/'.self::str($invitation['id']).'/accept');
        self::assertContains($this->api->client->getResponse()->getStatusCode(), [200, 204]);
        $this->api->as($guest)->get('/api/events/'.$event);
        self::assertStatus(200, $this->api);

        $this->actor()->get('/api/events/'.$event.'/managers');
        $managers = $this->api->members();
        self::assertSame(['ge@matrix.test', 'nouvelle-gestionnaire@matrix.test', 'event-manager-spare-a@matrix.test'], array_column($managers, 'email'));

        // Une gestionnaire ajoutée depuis moins de 7 jours ne retire pas un plus ancien.
        $ge = $this->api->em()->getRepository(EventManager::class)->findOneBy(['event' => $this->world->get('eventA'), 'user' => $this->user(Actor::GE)]);
        self::assertNotNull($ge);
        $this->api->em()->getConnection()->executeStatement('UPDATE event_manager SET added_at = :before WHERE id = :id', ['before' => '2027-01-01 10:00:00+00', 'id' => $ge->id->toRfc4122()]);
        $this->api->em()->refresh($ge);
        $this->api->as($guest)->delete('/api/event-managers/'.$ge->id->toRfc4122());
        self::assertConflict($this->api, 'manager_too_recent');

        // Un retrait vaut immédiatement.
        $this->actor()->delete('/api/event-managers/'.self::str($managers[1]['id']));
        self::assertStatus(204, $this->api);
        // NOTIF-07 : la personne retirée et les gestionnaires restants sont prévenus, pas l'auteur du retrait.
        $removed = array_filter($this->emails(), static fn (Email $mail): bool => 'Gestionnaire retiré : Festival A' === $mail->getSubject());
        self::assertEqualsCanonicalizing(['nouvelle-gestionnaire@matrix.test', 'event-manager-spare-a@matrix.test'], array_values(array_map(static fn (Email $mail): string => $mail->getTo()[0]->getAddress(), $removed)));
        $this->api->em()->clear();
        $this->api->as($guest)->get('/api/events/'.$event);
        self::assertStatus(404, $this->api);

        // Jamais le dernier gestionnaire, même par un super-administrateur.
        $last = $this->api->em()->getRepository(EventManager::class)->findOneBy(['event' => $this->world->get('eventA2')]);
        self::assertNotNull($last);
        foreach ([Actor::GE_OTHER, Actor::SA] as $actor) {
            $this->actor($actor)->delete('/api/event-managers/'.$last->id->toRfc4122());
            self::assertConflict($this->api, 'last_manager');
        }

        // SEC-24 : sans ré-authentification récente, refus.
        $this->api->as($this->user(Actor::GE), recentAuth: false)->delete('/api/event-managers/'.$this->id('eventManagerSpareA'));
        self::assertStatus(403, $this->api);
        self::assertSame('reauthentication_required', $this->api->code());
        self::assertSame(1, $this->api->dbInt('SELECT COUNT(*) FROM event_manager WHERE id = :id', ['id' => $this->id('eventManagerSpareA')]));

        self::assertContains('event.manager.added', $this->auditActions('eventA'));
        self::assertContains('event.manager.removed', $this->auditActions('eventA'));
    }

    public function testMyEventsAreFilteredAtTheSource(): void
    {
        $this->actor()->get('/api/events');
        self::assertSame(['Festival A 2025', 'Festival A 2026', 'Festival A — édition off', 'Festival A'], array_column($this->api->members(), 'name'));
        $festival = $this->api->members()[3];
        self::assertArrayNotHasKey('activeManagerCount', $festival, 'Annexe B : l\'état d\'un compte ne se déduit pas hors supervision.');
        self::assertSame([1, 1, 0, 0, false], [$festival['pendingProposals'], $festival['pendingVolunteers'], $festival['understaffedShifts'], $festival['openRequests'], $festival['finished']]);

        foreach (['upcoming' => ['Festival A — édition off', 'Festival A'], 'past' => ['Festival A 2026'], 'archived' => ['Festival A 2025'], 'draft' => []] as $scope => $names) {
            $this->actor()->get('/api/events?scope='.$scope);
            self::assertSame($names, array_column($this->api->members(), 'name'), $scope);
        }

        // Un gestionnaire de lieu ne gère aucun évènement : liste vide.
        $this->actor(Actor::GL)->get('/api/events');
        self::assertSame([], $this->api->members());

        // Supervision réservée au super-administrateur avec second facteur.
        $this->actor()->get('/api/events?all=true');
        self::assertStatus(403, $this->api);
        $this->actor(Actor::SA_NO_TOTP)->get('/api/events?all=true');
        self::assertStatus(403, $this->api);
        $this->actor(Actor::SA)->get('/api/events?all=true');
        self::assertStatus(200, $this->api);
        self::assertSame(6, $this->api->json()['totalItems']);
        self::assertGreaterThan(0, array_column($this->api->members(), 'activeManagerCount', 'id')[$this->id('eventA')]);
        // INST-06 : un évènement dont tous les gestionnaires sont désactivés est orphelin.
        $this->api->em()->getConnection()->executeStatement('UPDATE app_user SET disabled_at = now() WHERE id IN (SELECT user_id FROM event_manager WHERE event_id = :id)', ['id' => $this->id('eventA')]);
        $this->actor(Actor::SA)->get('/api/events?all=true');
        self::assertSame(0, array_column($this->api->members(), 'activeManagerCount', 'id')[$this->id('eventA')]);
        $this->actor(Actor::SA)->get('/api/events');
        self::assertSame([], $this->api->members());
    }

    /**
     * Les compteurs de la liste sont lus pour toute la page : chacun revient à son évènement.
     */
    public function testListCountersMatchEachDashboard(): void
    {
        $em = $this->api->em();
        $event = $this->object('eventA', Event::class);
        $em->persist($post = new VolunteerPost($event, 'Accueil du public'));
        foreach (['+1 hour', '+3 hours'] as $offset) {
            $shift = new VolunteerShift($post, $event, $event->startsAt->modify($offset), $event->startsAt->modify($offset)->modify('+1 hour'));
            $shift->minVolunteers = 2;
            $em->persist($shift);
        }
        $em->flush();

        $counters = ['pendingProposals' => 0, 'pendingVolunteers' => 0, 'understaffedShifts' => 0];
        $this->actor(Actor::SA)->get('/api/events?all=true');
        $rows = $this->api->members();
        self::assertCount(6, $rows);
        self::assertSame(2, array_column($rows, 'understaffedShifts', 'id')[$this->id('eventA')]);
        self::assertContains(0, array_column($rows, 'understaffedShifts'));

        foreach ($rows as $row) {
            self::assertIsString($row['id']);
            $this->actor(Actor::SA)->get(\sprintf('/api/events/%s/dashboard', $row['id']));
            $board = $this->api->json();
            self::assertSame(array_replace($counters, array_intersect_key($board, $counters)), array_replace($counters, array_intersect_key($row, $counters)), $row['id']);
            self::assertSame(array_sum(array_intersect_key($board, ['openCancellationRequests' => 0, 'openVolunteerRequests' => 0, 'pendingActivityUpdates' => 0])), $row['openRequests'], $row['id']);
        }
    }

    public function testPublicListAndPage(): void
    {
        $this->api->anonymous()->get('/api/public/events');
        self::assertStatus(200, $this->api);
        // À venir (le plus proche d'abord), puis terminés ; ni brouillon ni archivé.
        self::assertSame(['festival-a-off', 'festival-a', 'festival-b', 'festival-a-2026'], array_column($this->api->members(), 'slug'));
        self::assertSame([false, false, false, true], array_column($this->api->members(), 'finished'));
        self::assertSame('Le festival', $this->api->members()[1]['summary']);
        self::assertSame([true, true], [$this->api->members()[1]['proposalsOpen'], $this->api->members()[1]['volunteerApplicationsOpen']]);
        self::assertSame([false, false], [$this->api->members()[3]['proposalsOpen'], $this->api->members()[3]['volunteerApplicationsOpen']], 'Terminé : ouvertures effectives closes.');
        $this->api->get('/api/public/events?period=past');
        self::assertSame(['festival-a-2026'], array_column($this->api->members(), 'slug'));
        $this->api->get('/api/public/events?period=upcoming');
        self::assertCount(3, $this->api->members());

        $this->api->get('/api/public/events/festival-a');
        $page = $this->api->json();
        self::assertSame([$this->world->scalar('eventADay1'), $this->world->scalar('eventADay2'), '2027-04-21'], $page['days']);
        self::assertSame([true, true, true, true], [$page['schedulePublished'], $page['proposalsOpen'], $page['registrationsOpen'], $page['volunteerApplicationsOpen']]);
        self::assertSame('2027-04-19T12:00:00+02:00', $page['startsAt']);
        self::assertArrayNotHasKey('venueContactDetails', $page);

        // Ouvertures effectives : closes une fois l'évènement terminé.
        $this->api->get('/api/public/events/festival-a-2026');
        self::assertSame([true, false, false, false], [$this->api->json()['finished'], $this->api->json()['proposalsOpen'], $this->api->json()['registrationsOpen'], $this->api->json()['volunteerApplicationsOpen']]);

        foreach (['rencontres-a', 'festival-a-2025', 'inconnu'] as $slug) {
            $this->actor(Actor::SA)->get('/api/public/events/'.$slug);
            self::assertStatus(404, $this->api, $slug);
        }
    }

    public function testContextGivesOwnRolesOnly(): void
    {
        $uri = '/api/events/'.$this->id('eventA').'/context';
        foreach ([Actor::GE => ['manager'], Actor::RE => ['team_lead'], Actor::AN => ['host'], Actor::AN_PENDING => ['host'], Actor::BE_ASSIGNED => ['volunteer'], Actor::PA_OTHER => ['attendee'], Actor::SA => []] as $actor => $roles) {
            $this->actor($actor)->get($uri);
            self::assertStatus(200, $this->api, $actor);
            self::assertSame($roles, $this->api->json()['roles'], $actor);
        }
        foreach ([Actor::BE_DECLINED, Actor::GL, Actor::GE_OTHER, Actor::USER] as $actor) {
            $this->actor($actor)->get($uri);
            self::assertStatus(404, $this->api, $actor);
        }
    }

    public function testDashboardAndAlerts(): void
    {
        $uri = '/api/events/'.$this->id('eventA');

        $this->actor()->get($uri.'/alerts');
        self::assertSame([], $this->api->members());

        // Un créneau bénévole en manque, et AN_OTHER animant deux séances qui se recoupent.
        $em = $this->api->em();
        /** @var Event $event */
        $event = $this->world->get('eventA');
        $post = new VolunteerPost($event, 'Accueil du public');
        $shift = new VolunteerShift($post, $event, $event->startsAt, $event->startsAt->modify('+90 minutes'));
        $shift->minVolunteers = 3;
        /** @var Volunteer $volunteer */
        $volunteer = $this->world->get('volunteerA');
        $covered = new VolunteerShift($post, $event, $event->startsAt->modify('+3 hours'), $event->startsAt->modify('+4 hours'));
        $em->persist($post);
        $em->persist($shift);
        $em->persist($covered);
        $em->persist(new ShiftAssignment($shift, $volunteer, AssignmentOrigin::Manager, $this->world->now()));
        $em->persist(new ShiftAssignment($covered, $volunteer, AssignmentOrigin::Manager, $this->world->now()));
        /** @var Session $closed */
        $closed = $this->world->get('sessionClosedA');
        $host = new SessionHost($closed, 'Animateur AN_OTHER');
        $host->user = $this->user(Actor::AN_OTHER);
        $host->position = 5;
        $em->persist($host);
        /** @var Session $sessionA */
        $sessionA = $this->world->get('sessionA');
        $overlapping = new SessionHost($sessionA, 'Animateur AN_OTHER');
        $overlapping->user = $this->user(Actor::AN_OTHER);
        $overlapping->position = 5;
        $em->persist($overlapping);
        $em->flush();

        $this->actor()->get($uri.'/alerts');
        self::assertStatus(200, $this->api);
        $alerts = $this->api->members();
        self::assertSame(['shift_understaffed', 'host_overlap'], array_column($alerts, 'code'), 'Liste complète : sessionA et sessionClosedA sont adjacentes, sessionA et sessionOtherA se recoupent.');
        self::assertSame([['type' => 'shift', 'id' => $shift->id->toRfc4122(), 'label' => 'Accueil du public']], array_map(static fn (array $s): array => ['type' => $s['type'], 'id' => $s['id'], 'label' => $s['label']], self::rows($alerts[0]['subjects'])));
        $subjects = self::rows($alerts[1]['subjects']);
        self::assertSame(['user', 'session', 'session'], array_column($subjects, 'type'));
        self::assertSame($this->user(Actor::AN_OTHER)->getId()->toRfc4122(), $subjects[0]['id']);
        self::assertEqualsCanonicalizing([$this->id('sessionA'), $this->id('sessionOtherA')], [$subjects[1]['id'], $subjects[2]['id']]);

        $this->api->get($uri.'/dashboard');
        $dashboard = $this->api->json();
        self::assertSame(
            ['published', true, 1, 4, 1, 0, 3, 48, 0, 1, 3, 1, 0, 0, 0, 2],
            [$dashboard['status'], $dashboard['schedulePublished'], $dashboard['emptySlots'], $dashboard['filledSlots'], $dashboard['pendingProposals'], $dashboard['shortlistedProposals'], $dashboard['seatsTaken'], $dashboard['totalCapacity'], $dashboard['unlimitedSessions'], $dashboard['understaffedShifts'], $dashboard['hoursToFill'], $dashboard['pendingVolunteers'], $dashboard['openCancellationRequests'], $dashboard['openVolunteerRequests'], $dashboard['pendingActivityUpdates'], $dashboard['alertCount']],
        );
    }

    public function testAnonymizeAfterTheEnd(): void
    {
        $this->actor()->post('/api/events/'.$this->id('eventA').'/anonymize', ['version' => 1, 'confirm' => true]);
        self::assertConflict($this->api, 'event_not_finished');

        $uri = '/api/events/'.$this->id('eventPastA').'/anonymize';
        $this->actor()->post($uri, ['version' => 1]);
        self::assertConflict($this->api, 'confirmation_required');
        $this->api->as($this->user(Actor::GE), recentAuth: false)->post($uri, ['version' => 1, 'confirm' => true]);
        self::assertStatus(403, $this->api);
        self::assertSame('reauthentication_required', $this->api->code());
        self::assertSame('Visiteuse de l\'édition passée', $this->api->dbString('SELECT name FROM registration WHERE id = :id', ['id' => $this->id('registrationPastA')]));

        $this->actor()->post($uri, ['version' => 1, 'confirm' => true]);
        self::assertStatus(200, $this->api);
        self::assertArrayHasKey('anonymizedAt', $this->api->json());

        $registration = $this->api->em()->getConnection()->fetchAssociative('SELECT name, user_id, party_size, status, anonymized_at FROM registration WHERE id = :id', ['id' => $this->id('registrationPastA')]);
        self::assertIsArray($registration);
        self::assertSame(['Anonyme', null, 2, 'confirmed'], [$registration['name'], $registration['user_id'], $registration['party_size'], $registration['status']]);
        self::assertNotNull($registration['anonymized_at']);
        $volunteer = $this->api->em()->getConnection()->fetchAssociative('SELECT name, user_id, status FROM volunteer WHERE id = :id', ['id' => $this->id('volunteerPastA')]);
        self::assertSame(['name' => 'Anonyme', 'user_id' => null, 'status' => 'accepted'], $volunteer);
        // Les autres évènements ne sont pas touchés.
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM registration WHERE name = :name AND id <> :id', ['name' => 'Anonyme', 'id' => $this->id('registrationPastA')]));
        self::assertSame(['event.event.anonymized'], $this->auditActions('eventPastA'));
    }

    public function testAccountDeletionIsBlockedForTheLastManagerAndTheSoleHost(): void
    {
        $deletion = Services::get(static::getContainer(), AccountDeletion::class);

        $blockers = array_map(static fn ($b): array => [$b->code, $b->objectType, $b->label], $deletion->blockers($this->user(Actor::GE_OTHER)));
        self::assertContains(['last_manager', 'Event', 'Rencontres A (brouillon)'], $blockers);

        // GE a un co-gestionnaire sur l'évènement A, mais reste seul sur ses trois autres évènements.
        $codes = array_map(static fn ($b): string => $b->label, array_filter($deletion->blockers($this->user(Actor::GE)), static fn ($b): bool => 'last_manager' === $b->code && 'Event' === $b->objectType));
        self::assertEqualsCanonicalizing(['Festival A — édition off', 'Festival A 2026', 'Festival A 2025'], array_values($codes));

        // AN_OTHER est seul animateur d'une séance à venir ; AN partage les siennes avec CO_HOST.
        $soleHost = array_filter($deletion->blockers($this->user(Actor::AN_OTHER)), static fn ($b): bool => 'sole_host_of_upcoming_session' === $b->code);
        self::assertCount(1, $soleHost);
        self::assertSame([], array_filter($deletion->blockers($this->user(Actor::AN)), static fn ($b): bool => 'sole_host_of_upcoming_session' === $b->code));
    }
}

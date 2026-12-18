<?php

declare(strict_types=1);

namespace App\Tests\Security\Review;

use App\Tests\Security\Matrix\Actor;
use App\Tests\Security\Matrix\DatabaseSnapshot;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Attaques repoussées : identifiants d'une autre association (ou d'un objet qu'on ne gère pas) placés
 * dans le **corps** par un gestionnaire légitime. Refus attendu, sans écriture, sans rien nommer.
 */
final class CrossReferenceReviewTest extends ReviewTestCase
{
    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('bodies')]
    public function testForeignReferenceInTheBodyIsRefused(string $actor, string $method, string $path, array $body): void
    {
        $path = (string) preg_replace_callback('/@(\w+)/', fn (array $m): string => $this->id($m[1]), $path);
        array_walk_recursive($body, function (mixed &$value): void {
            if (\is_string($value) && str_starts_with($value, '@')) {
                $value = $this->id(substr($value, 1));
            }
        });
        $this->actor($actor);
        $connection = $this->api->em()->getConnection();
        $before = DatabaseSnapshot::take($connection);
        $this->api->request($method, $path, $body);

        self::assertContains($this->httpStatus(), [404, 422], $this->rawBody());
        self::assertSame([], DatabaseSnapshot::changedTables($before, DatabaseSnapshot::take($connection)));
        foreach (['Festival B', 'associations B', 'Accueil B', 'Animatrice B', 'Participante B', 'host-b@', 'Ombres de B'] as $foreign) {
            self::assertStringNotContainsString($foreign, $this->rawBody());
        }
    }

    /**
     * @return iterable<string, array{string, string, string, array<string, mixed>}>
     */
    public static function bodies(): iterable
    {
        $slot = ['startsAt' => '@freeRangeAStartsAt', 'endsAt' => '@freeRangeAEndsAt'];
        $shift = ['startsAt' => '@freeStartsAt', 'endsAt' => '@freeEndsAt'];
        yield 'créneau sur un emplacement du lieu B' => [Actor::GE, 'POST', '/api/events/@eventA/time-slots', ['locationId' => '@locationRoomB'] + $slot];
        yield 'lot de créneaux, un emplacement de B' => [Actor::GE, 'POST', '/api/events/@eventA/time-slots/batch', ['locationIds' => ['@locationUnplacedA', '@locationRoomB'], 'days' => ['@eventADay2'], 'dayStart' => '09:00', 'dayEnd' => '11:00', 'durationMinutes' => 60]];
        yield 'créneau déplacé vers B' => [Actor::GE, 'PUT', '/api/time-slots/@timeSlotEmptyA', ['locationId' => '@locationRoomB', 'version' => 1] + $slot];
        yield 'séance déplacée sur un créneau de B' => [Actor::GE, 'POST', '/api/sessions/@sessionA/move', ['timeSlotId' => '@timeSlotEmptyB', 'version' => 1]];
        yield 'proposition placée sur un créneau de B' => [Actor::GE, 'POST', '/api/proposals/@proposalA/place', ['version' => 1, 'timeSlotId' => '@timeSlotEmptyB']];
        yield 'activité de l\'organisation B' => [Actor::GE, 'POST', '/api/time-slots/@timeSlotEmptyA/place-organization-activity', ['activityId' => '@organizationActivityB']];
        yield 'activité d\'un animateur placée sans proposition' => [Actor::GE, 'POST', '/api/time-slots/@timeSlotEmptyA/place-organization-activity', ['activityId' => '@activityB']];
        yield 'plans affichés du lieu B' => [Actor::GE, 'PUT', '/api/events/@eventA/displayed-maps', ['mapIds' => ['@mapB'], 'version' => 1]];
        yield 'plan brouillon du lieu A' => [Actor::GE, 'PUT', '/api/events/@eventA/displayed-maps', ['mapIds' => ['@mapDraftA'], 'version' => 1]];
        yield 'couverture d\'un autre évènement' => [Actor::GE, 'PUT', '/api/events/@eventA', ['name' => 'Festival A', 'slug' => 'festival-a', 'coverId' => '@eventCoverA2', 'version' => 1]];
        yield 'image de plan en couverture' => [Actor::GE, 'PUT', '/api/events/@eventA', ['name' => 'Festival A', 'slug' => 'festival-a', 'coverId' => '@mapDraftImageA', 'version' => 1]];
        yield 'changement vers un lieu étranger' => [Actor::GE, 'POST', '/api/events/@eventA/change-venue', ['venueId' => '@venueB', 'version' => 1]];
        yield 'évènement créé dans un lieu étranger' => [Actor::AD_GL, 'POST', '/api/events', ['name' => 'Intrus', 'venueId' => '@venueB', 'startsAt' => '@newEventStartsAt', 'endsAt' => '@newEventEndsAt', 'timezone' => 'Europe/Paris']];
        yield 'image de B sur un plan de A' => [Actor::GL, 'POST', '/api/venues/@venueA/maps', ['name' => 'Copie', 'imageId' => '@mapImageB']];
        yield 'emplacement de B sur un plan de A' => [Actor::GL, 'POST', '/api/maps/@mapDraftA/elements', ['locationId' => '@locationRoomB', 'shape' => 'marker', 'points' => [['x' => 0.5, 'y' => 0.5]]]];
        yield 'emplacement rangé dans le lieu B' => [Actor::GL, 'POST', '/api/venues/@venueA/locations', ['type' => 'room', 'name' => 'Intrus', 'parentId' => '@locationFloorB']];
        yield 'emplacement déplacé dans le lieu B' => [Actor::GL, 'POST', '/api/locations/@locationRoomA/move', ['position' => 0, 'version' => 1, 'parentId' => '@locationFloorB']];
        yield 'poste dans une équipe de B' => [Actor::GE, 'POST', '/api/events/@eventA/volunteer-posts', ['name' => 'Intrus', 'teamId' => '@teamB']];
        yield 'poste dans une équipe non gérée' => [Actor::RE, 'POST', '/api/events/@eventA/volunteer-posts', ['name' => 'Intrus', 'teamId' => '@teamA2']];
        yield 'poste sur un emplacement de B' => [Actor::GE, 'POST', '/api/events/@eventA/volunteer-posts', ['name' => 'Intrus', 'locationId' => '@locationRoomB']];
        yield 'poste déplacé vers une équipe non gérée' => [Actor::RE, 'PUT', '/api/volunteer-posts/@postA', ['name' => 'Accueil', 'teamId' => '@teamA2', 'version' => 1]];
        yield 'créneau bénévole lié à une séance de B' => [Actor::GE, 'POST', '/api/volunteer-posts/@postA/shifts', ['sessionId' => '@sessionB'] + $shift];
        yield 'créneau bénévole tiré d\'une séance de B' => [Actor::GE, 'POST', '/api/volunteer-posts/@postA/shifts/from-session', ['sessionId' => '@sessionB']];
        yield 'créneau bénévole déplacé vers un poste de B' => [Actor::GE, 'PUT', '/api/volunteer-shifts/@shiftFreeA', ['postId' => '@postB', 'version' => 1] + $shift];
        yield 'créneau bénévole déplacé vers une équipe non gérée' => [Actor::RE, 'PUT', '/api/volunteer-shifts/@shiftFreeA', ['postId' => '@postFreeA2', 'version' => 1] + $shift];
        yield 'bénévole de B affecté' => [Actor::GE, 'POST', '/api/volunteer-shifts/@shiftFreeA/assignments', ['volunteerId' => '@volunteerB']];
        yield 'bénévole de B affecté par un responsable' => [Actor::RE, 'POST', '/api/volunteer-shifts/@shiftFreeA/assignments', ['volunteerId' => '@volunteerB']];
        yield 'souhait accepté sur un créneau de B' => [Actor::GE, 'POST', '/api/shift-wishes/@wishA/accept', ['mode' => 'existing', 'shiftId' => '@shiftB']];
        yield 'demande satisfaite par un poste de B' => [Actor::GE, 'POST', '/api/volunteer-requests/@volunteerRequestA/fulfil', ['postId' => '@postB'] + $shift];
        yield 'souhait sur un poste de B' => [Actor::BE_ASSIGNED, 'POST', '/api/me/volunteering/@volunteerA/wishes', ['postId' => '@postB']];
        yield 'libre-service sur un créneau de B' => [Actor::BE_ASSIGNED, 'POST', '/api/me/volunteering/@volunteerA/self-assign', ['shiftId' => '@shiftSelfB']];
        yield 'logo d\'un autre usage' => [Actor::GE, 'POST', '/api/events/@eventA/badge-types', ['name' => 'Presse', 'printedLabel' => 'PRESSE', 'color' => '#112233', 'logoId' => '@mapImageA']];
        yield 'badges d\'une équipe de B' => [Actor::GE, 'POST', '/api/badge-types/@badgeTypeA/entries/from-source', ['source' => 'volunteers', 'teamId' => '@teamB']];
        yield 'PDF d\'une entrée de B' => [Actor::GE, 'POST', '/api/badge-types/@badgeTypeA/pdf', ['entryIds' => ['@badgeEntryB']]];
        yield 'activité d\'autrui proposée' => [Actor::AN_OTHER, 'POST', '/api/events/@eventB/proposals', ['activityId' => '@activityA']];
        yield 'inscriptions d\'un compte jamais vu' => [Actor::GE, 'POST', '/api/events/@eventA/registrants/cancel-all', ['userId' => '@userRegistrantB']];
        yield 'retrait de souhait d\'autrui par lien' => [Actor::USER, 'POST', '/api/public/volunteer-links/withdraw-wish', ['token' => '@volunteerManageToken', 'targetId' => '@wishA']];
        yield 'désistement d\'autrui par lien' => [Actor::USER, 'POST', '/api/public/volunteer-links/resign', ['token' => '@volunteerManageToken', 'targetId' => '@assignmentA']];
    }

    /**
     * L'identifiant d'URL accepte plusieurs écritures (base 58, base 32) : le contrôle porte sur l'objet.
     */
    #[DataProvider('encodings')]
    public function testAlternateUuidEncodingsDoNotBypassTheVoters(string $encoding): void
    {
        foreach (['venueB' => '/api/venues/%s', 'eventB' => '/api/events/%s', 'sessionB' => '/api/sessions/%s', 'volunteerB' => '/api/volunteers/%s'] as $name => $path) {
            $uuid = Uuid::fromString($this->id($name));
            $this->actor(Actor::GE)->get(\sprintf($path, 'base58' === $encoding ? $uuid->toBase58() : $uuid->toBase32()));
            self::assertSame(404, $this->httpStatus(), $name);
        }
        $venue = Uuid::fromString($this->id('venueB'));
        $this->actor(Actor::AD_GL)->post('/api/events', ['name' => 'Intrus', 'venueId' => 'base58' === $encoding ? $venue->toBase58() : $venue->toBase32(), 'startsAt' => $this->id('newEventStartsAt'), 'endsAt' => $this->id('newEventEndsAt'), 'timezone' => 'Europe/Paris']);
        self::assertGreaterThanOrEqual(400, $this->httpStatus());
        self::assertLessThan(500, $this->httpStatus(), $this->rawBody());
        $this->actor(Actor::AN_OTHER)->post('/api/events/'.$this->id('eventA').'/proposals', ['activityId' => Uuid::fromString($this->id('activityB'))->toBase58()]);
        self::assertGreaterThanOrEqual(400, $this->httpStatus());
        self::assertLessThan(500, $this->httpStatus(), $this->rawBody());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function encodings(): iterable
    {
        yield 'base 58' => ['base58'];
        yield 'base 32' => ['base32'];
    }

    /**
     * `reauthentication_required` n'est jamais répondu sur un objet auquel l'appelant n'a pas droit :
     * même réponse, octet pour octet, que pour un objet inexistant.
     */
    #[DataProvider('sensitiveOperations')]
    public function testReauthenticationNeverRevealsAForeignObject(string $method, string $path, string $foreign): void
    {
        $user = $this->world->user(Actor::USER);
        $this->api->as($user, recentAuth: false)->request($method, \sprintf($path, $this->id($foreign)), []);
        $existing = [$this->httpStatus(), $this->rawBody()];
        $this->api->as($user, recentAuth: false)->request($method, \sprintf($path, '01890000-0000-7000-8000-000000000000'), []);

        self::assertSame(404, $existing[0], $existing[1]);
        self::assertSame($existing, [$this->httpStatus(), $this->rawBody()]);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function sensitiveOperations(): iterable
    {
        yield 'anonymiser' => ['POST', '/api/events/%s/anonymize', 'eventPastA'];
        yield 'retirer un gestionnaire d\'évènement' => ['DELETE', '/api/event-managers/%s', 'eventManagerSpareA'];
        yield 'retirer un gestionnaire de lieu' => ['DELETE', '/api/venue-managers/%s', 'venueManagerSpareA'];
    }

    /** Créer un évènement dans un lieu étranger, inexistant ou mal écrit : même réponse. */
    public function testEventCreationDoesNotRevealVenues(): void
    {
        $answers = [];
        foreach ([$this->id('venueB'), '01890000-0000-7000-8000-000000000000'] as $venue) {
            $this->actor(Actor::AD_GL)->post('/api/events', ['name' => 'Intrus', 'venueId' => $venue, 'startsAt' => $this->id('newEventStartsAt'), 'endsAt' => $this->id('newEventEndsAt'), 'timezone' => 'Europe/Paris']);
            $answers[] = [$this->httpStatus(), $this->rawBody()];
        }
        self::assertSame(404, $answers[0][0]);
        self::assertSame($answers[0], $answers[1]);
    }

    /** Même contrôle pour l'invitation, dont la cible est dans le corps. */
    public function testInvitationToAForeignTargetAnswersAsForAnUnknownOne(): void
    {
        $user = $this->world->user(Actor::USER);
        foreach (['event_manager' => 'eventA', 'venue_manager' => 'venueA', 'venue_authorized_organizer' => 'venueA', 'co_host' => 'activityA', 'team_lead' => 'teamA', 'guest_host' => 'sessionA'] as $type => $target) {
            $answers = [];
            foreach ([$this->id($target), '01890000-0000-7000-8000-000000000000'] as $id) {
                $this->api->as($user, recentAuth: false)->post('/api/invitations', ['type' => $type, 'targetId' => $id, 'email' => 'x@example.test']);
                $answers[] = [$this->httpStatus(), $this->rawBody()];
            }
            self::assertSame(404, $answers[0][0], $type.' '.$answers[0][1]);
            self::assertSame($answers[0], $answers[1], $type);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Schedule;

use App\Entity\Event;
use App\Entity\Location;
use App\Entity\TimeSlot;
use App\Tests\Event\EventApiTestCase;
use App\Tests\Security\Matrix\Actor;

/**
 * Créneaux du programme : création, chevauchement hiérarchique, série, modification, suppression
 * (PROG-02 à PROG-04, PROG-10, PROG-R1 à PROG-R4).
 */
final class TimeSlotTest extends EventApiTestCase
{
    /**
     * @param array<string, mixed> $more
     */
    private function create(string $location, string $from, string $to, array $more = []): void
    {
        $this->actor()->post('/api/events/'.$this->id('eventA').'/time-slots', $more + ['locationId' => $this->id($location), 'startsAt' => $this->at($from), 'endsAt' => $this->at($to)]);
    }

    /**
     * @return list<mixed> identifiants des créneaux en conflit
     */
    private function conflicts(): array
    {
        self::assertConflict($this->api, 'slot_overlap');

        return array_column(self::rows($this->api->json()['conflicts']), 'id');
    }

    public function testASlotNeedsAFreePeriodInsideTheEvent(): void
    {
        // Adjacent à sessionA (14 h–16 h) : 13 h–14 h est libre (PROG-R1, intervalle semi-ouvert).
        $this->create('locationRoomA', '+1 hour', '+2 hours', ['proposable' => true, 'equipment' => '  Micro  ']);
        self::assertStatus(201, $this->api);
        $slot = $this->api->json();
        self::assertSame([$this->at('+1 hour'), $this->at('+2 hours'), true, true, 'Micro', 1], [$slot['startsAt'], $slot['endsAt'], $slot['exclusive'], $slot['proposable'], $slot['equipment'], $slot['version']]);
        self::assertArrayNotHasKey('session', $slot);

        $this->create('locationRoomA', '+90 minutes', '+150 minutes');
        self::assertEqualsCanonicalizing([$slot['id'], $this->id('timeSlotA')], $this->conflicts());
        self::assertSame(['id', 'locationId', 'startsAt', 'endsAt'], array_keys(self::rows($this->api->json()['conflicts'])[0]));

        // PROG-R3 : dans les dates de l'évènement, durée positive.
        $this->create('locationRoomA', '-1 hour', '+30 minutes');
        self::assertViolation($this->api, 'startsAt', 'slot.outside_event');
        $this->create('locationRoomA', '+47 hours', '+49 hours');
        self::assertViolation($this->api, 'endsAt', 'slot.outside_event');
        $this->create('locationRoomA', '+1 hour', '+1 hour');
        self::assertViolation($this->api, 'endsAt', 'range.invalid');
    }

    public function testReferencesInTheBodyAreChecked(): void
    {
        // SEC-07 : l'emplacement d'un autre lieu répond comme un emplacement inconnu.
        $this->create('locationRoomB', '+20 hours', '+21 hours');
        self::assertViolation($this->api, 'locationId', 'location.unknown');
        $this->actor()->post('/api/events/'.$this->id('eventA').'/time-slots', ['locationId' => '018f0000-0000-7000-8000-000000000000', 'startsAt' => $this->at('+20 hours'), 'endsAt' => $this->at('+21 hours')]);
        self::assertViolation($this->api, 'locationId', 'location.unknown');
        $this->create('locationInactiveA', '+20 hours', '+21 hours');
        self::assertViolation($this->api, 'locationId', 'location.inactive');

        // Même contrôle à la modification et en série.
        $this->actor()->put('/api/time-slots/'.$this->id('timeSlotEmptyA'), ['locationId' => $this->id('locationRoomB'), 'startsAt' => $this->at('+6 hours'), 'endsAt' => $this->at('+7 hours'), 'version' => 1]);
        self::assertViolation($this->api, 'locationId', 'location.unknown');
        $this->batch(['locationIds' => [$this->id('locationRoomA'), $this->id('locationRoomB')]]);
        self::assertViolation($this->api, 'locationIds[1]', 'location.unknown');
    }

    /**
     * PROG-R2 : étage, salle, stand. Un créneau exclusif occupe aussi ses sous-emplacements ; un
     * créneau non exclusif laisse les sous-emplacements libres, mais jamais son propre emplacement.
     */
    public function testOverlapFollowsTheHierarchy(): void
    {
        // Le stand est dans la salle de sessionA (14 h–16 h, exclusive).
        $this->create('locationBoothA', '+3 hours', '+5 hours');
        self::assertEqualsCanonicalizing([$this->id('timeSlotA'), $this->id('timeSlotClosedA')], $this->conflicts());

        // L'étage entier, exclusif, recoupe la salle ; non exclusif, il cohabite avec elle.
        $this->create('locationFloorA', '+2 hours', '+3 hours');
        self::assertContains($this->id('timeSlotA'), $this->conflicts());
        $this->create('locationFloorA', '+2 hours', '+3 hours', ['exclusive' => false]);
        self::assertStatus(201, $this->api);
        $floor = $this->api->json()['id'];

        // … mais deux créneaux du même emplacement se recoupent toujours, exclusifs ou non.
        $this->create('locationFloorA', '+150 minutes', '+4 hours', ['exclusive' => false]);
        self::assertSame([$floor], $this->conflicts());

        // Un stand occupé, puis sa salle : non exclusive, elle cohabite ; exclusive, non.
        $this->create('locationBoothA', '+10 hours', '+11 hours');
        self::assertStatus(201, $this->api);
        $booth = $this->api->json()['id'];
        $this->create('locationRoomA', '+10 hours', '+11 hours');
        self::assertSame([$booth], $this->conflicts());
        $this->create('locationRoomA', '+10 hours', '+11 hours', ['exclusive' => false]);
        self::assertStatus(201, $this->api);
        $room = $this->api->json();

        // La rendre exclusive ensuite est refusé tant que le stand est occupé.
        $this->actor()->put('/api/time-slots/'.self::str($room['id']), ['locationId' => $room['locationId'], 'startsAt' => $room['startsAt'], 'endsAt' => $room['endsAt'], 'version' => 1, 'exclusive' => true]);
        self::assertSame([$booth], $this->conflicts());
        // L'étage exclusif voit le stand à deux niveaux d'écart.
        $this->create('locationFloorA', '+10 hours', '+11 hours');
        self::assertEqualsCanonicalizing([$booth, $room['id']], $this->conflicts());
    }

    public function testAnotherEventOfTheVenueOnlyWarns(): void
    {
        // SEC-21 : l'autre évènement ne bloque pas, seule sa plage horaire est montrée.
        $em = $this->api->em();
        $other = $this->object('eventA2', Event::class);
        $event = $this->object('eventA', Event::class);
        $em->persist(new TimeSlot($other, $this->object('locationRoomA', Location::class), $event->startsAt->modify('+10 hours'), $event->startsAt->modify('+12 hours')));
        $em->flush();

        $this->create('locationRoomA', '+11 hours', '+13 hours');
        self::assertStatus(201, $this->api);
        self::assertSame([['startsAt' => $this->at('+10 hours'), 'endsAt' => $this->at('+12 hours')]], array_map(static fn (array $r): array => ['startsAt' => $r['startsAt'], 'endsAt' => $r['endsAt']], self::rows($this->api->json()['otherEventOverlaps'])));
        self::assertStringNotContainsString($other->id->toRfc4122(), $this->api->content());
        self::assertStringNotContainsString($other->name, $this->api->content());
    }

    /**
     * @param array<string, mixed> $more
     */
    private function batch(array $more = [], bool $dryRun = false): void
    {
        $this->actor()->post('/api/events/'.$this->id('eventA').'/time-slots/batch'.($dryRun ? '?dryRun=true' : ''), $more + [
            'locationIds' => [$this->id('locationRoomA'), $this->id('locationUnplacedA')],
            'days' => [$this->id('eventADay1'), $this->id('eventADay2')],
            'dayStart' => '10:00',
            'dayEnd' => '14:30',
            'durationMinutes' => 60,
            'breakMinutes' => 30,
        ]);
    }

    public function testBatchSkipsConflictsAndPeriodsOutsideTheEvent(): void
    {
        $count = fn (): int => $this->api->dbInt('SELECT COUNT(*) FROM time_slot WHERE event_id = :id', ['id' => $this->id('eventA')]);
        $before = $count();

        // 10 h, 11 h 30, 13 h : le jour 1 commence à midi, seul 13 h passe.
        $this->batch(dryRun: true);
        self::assertStatus(200, $this->api);
        $preview = $this->api->json();
        self::assertSame([false, 8, 4], [$preview['applied'], \count(self::rows($preview['created'])), \count(self::rows($preview['skipped']))]);
        self::assertSame($before, $count(), 'L\'aperçu n\'écrit rien.');

        $this->batch();
        $done = $this->api->json();
        $periods = static fn (mixed $slots): array => array_map(static fn (array $s): array => [$s['locationId'], $s['startsAt'], $s['endsAt']], self::rows($slots));
        self::assertTrue($done['applied']);
        self::assertSame([$periods($preview['created']), $periods($preview['skipped'])], [$periods($done['created']), $periods($done['skipped'])], 'L\'aperçu dit exactement ce qui sera fait.');
        self::assertSame($before + 8, $count());

        // Une seconde fois : tout est en conflit.
        $this->batch();
        self::assertSame([[], 12], [$this->api->json()['created'], \count(self::rows($this->api->json()['skipped']))]);

        // Une salle et son stand demandés ensemble : le second recoupe le premier.
        $this->batch(['locationIds' => [$this->id('locationRoomA'), $this->id('locationBoothA')], 'days' => [$this->id('eventADay2')], 'dayStart' => '20:00', 'dayEnd' => '21:00', 'breakMinutes' => 0]);
        self::assertSame([$this->id('locationRoomA')], array_column(self::rows($this->api->json()['created']), 'locationId'));
        self::assertSame([$this->id('locationBoothA')], array_column(self::rows($this->api->json()['skipped']), 'locationId'));

        $this->batch(['durationMinutes' => 5, 'breakMinutes' => 0, 'dayStart' => '00:00', 'dayEnd' => '23:59', 'days' => array_map(static fn (int $d): string => \sprintf('2027-04-%02d', $d), range(1, 30))]);
        self::assertViolation($this->api, 'days', 'batch.too_large');
    }

    public function testAnEmptySlotIsUpdatedAndDeletedAFilledOneIsNot(): void
    {
        $uri = '/api/time-slots/'.$this->id('timeSlotEmptyA');
        $body = ['locationId' => $this->id('locationRoomA'), 'startsAt' => $this->at('+6 hours'), 'endsAt' => $this->at('+8 hours'), 'version' => 1];

        $this->actor()->put($uri, ['version' => 3] + $body);
        self::assertConflict($this->api, 'stale_object');
        // Il s'agrandit sur sa propre plage : un créneau ne se chevauche pas lui-même.
        $this->api->put($uri, $body);
        self::assertStatus(200, $this->api);
        self::assertSame([$this->at('+8 hours'), 2, false], [$this->api->json()['endsAt'], $this->api->json()['version'], $this->api->json()['proposable']]);
        $this->api->put($uri, ['startsAt' => $this->at('+5 hours'), 'version' => 2] + $body);
        self::assertSame([$this->id('timeSlotClosedA')], $this->conflicts());

        $this->api->delete('/api/time-slots/'.$this->id('timeSlotA'));
        self::assertConflict($this->api, 'slot_filled');
        $this->api->delete($uri);
        self::assertStatus(204, $this->api);
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM time_slot WHERE id = :id', ['id' => $this->id('timeSlotEmptyA')]));
    }

    public function testUpdatingAFilledSlotMovesItsSession(): void
    {
        $this->actor()->put('/api/time-slots/'.$this->id('timeSlotOtherA'), ['locationId' => $this->id('locationUnplacedA'), 'startsAt' => $this->at('+3 hours'), 'endsAt' => $this->at('+5 hours'), 'version' => 1, 'reason' => 'Retard du train']);
        self::assertStatus(200, $this->api);
        self::assertSame($this->id('sessionOtherA'), ((array) $this->api->json()['session'])['id'] ?? null);

        $mails = array_values(array_filter($this->emails(), static fn ($mail): bool => str_starts_with((string) $mail->getSubject(), 'Séance déplacée')));
        self::assertContains($this->user(Actor::AN_OTHER)->getEmail(), array_map(static fn ($mail): string => $mail->getTo()[0]->getAddress(), $mails));
        self::assertStringContainsString('Retard du train', (string) $mails[0]->getTextBody());

        $this->api->get('/api/sessions/'.$this->id('sessionOtherA'));
        self::assertSame([$this->at('+3 hours'), $this->at('+5 hours'), 1], [$this->api->json()['startsAt'], $this->api->json()['endsAt'], $this->api->json()['registrationCount']]);
    }

    public function testASlotOfAnotherEventDoesNotExist(): void
    {
        foreach ([Actor::GE, Actor::GE_OTHER, Actor::AN] as $actor) {
            $this->actor($actor)->delete('/api/time-slots/'.$this->id('timeSlotEmptyB'));
            self::assertStatus(404, $this->api, $actor);
            $this->actor($actor)->post('/api/events/'.$this->id('eventB').'/time-slots', ['locationId' => $this->id('locationRoomB'), 'startsAt' => $this->at('+1 hour'), 'endsAt' => $this->at('+2 hours')]);
            self::assertStatus(404, $this->api, $actor);
        }
    }

    public function testTheTimelineOfADayUsesTheEventTimezone(): void
    {
        // 23 h 30 – 1 h 30, à cheval sur minuit : au jour de son début (PROG-R4).
        $this->create('locationUnplacedA', '+690 minutes', '+810 minutes');
        self::assertStatus(201, $this->api);
        $late = $this->api->json()['id'];
        // 0 h 30 à Paris = 22 h 30 UTC la veille : bien au jour 2.
        $this->create('locationRoomA', '+750 minutes', '+13 hours');
        self::assertStatus(201, $this->api);
        $early = $this->api->json()['id'];

        $uri = '/api/events/'.$this->id('eventA').'/time-slots';
        $this->api->get($uri.'?day='.$this->id('eventADay1'));
        $day1 = array_column($this->api->members(), 'id');
        self::assertContains($late, $day1);
        self::assertNotContains($early, $day1);
        $this->api->get($uri.'?day='.$this->id('eventADay2'));
        $day2 = array_column($this->api->members(), 'id');
        self::assertSame($early, $day2[0]);
        self::assertNotContains($late, $day2);

        // Filtres : sous-emplacements compris ; un emplacement d'un autre lieu ne correspond à rien.
        $this->api->get($uri.'?state=empty&locationId='.$this->id('locationFloorA').'&day='.$this->id('eventADay1'));
        self::assertContains($this->id('timeSlotEmptyA'), array_column($this->api->members(), 'id'));
        self::assertNotContains($this->id('timeSlotA'), array_column($this->api->members(), 'id'));
        $this->api->get($uri.'?day='.$this->id('eventADay1').'&locationId='.$this->id('locationRoomB'));
        self::assertSame([], $this->api->members());
        $this->api->get($uri.'?day=2027-02-30');
        self::assertStatus(422, $this->api);
        $this->api->get($uri);
        self::assertStatus(422, $this->api);
    }
}

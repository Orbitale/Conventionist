<?php

declare(strict_types=1);

namespace App\Tests\Schedule;

use App\Entity\TimeSlot;
use App\Tests\Event\EventApiTestCase;
use App\Tests\Security\Matrix\Actor;

/**
 * Programme public et export : visibilité par toutes les routes, jours dans le fuseau, filtres,
 * page d'emplacement, CSV (PUB-03 à PUB-06, EVT-14, SEC-25, PROG-11, SEC-08).
 */
final class PublicScheduleTest extends EventApiTestCase
{
    /**
     * @return list<string> toutes les routes publiques qui montrent le programme de l'évènement A
     */
    private function publicRoutes(): array
    {
        return [
            '/api/public/events/festival-a/sessions?day='.$this->id('eventADay1'),
            '/api/public/events/festival-a/locations',
            '/api/public/events/festival-a/locations/'.$this->id('locationRoomA').'/sessions',
            '/api/public/sessions/'.$this->id('sessionA'),
        ];
    }

    public function testTheScheduleIsHiddenEverywhereUntilPublished(): void
    {
        $event = ['id' => $this->id('eventA')];
        $connection = $this->api->em()->getConnection();
        foreach (['' => 200, "schedule_published = false, status = 'published'" => 404, "schedule_published = true, status = 'draft'" => 404, "schedule_published = true, status = 'archived'" => 404] as $set => $status) {
            if ('' !== $set) {
                $connection->executeStatement('UPDATE event SET '.$set.' WHERE id = :id', $event);
                $this->api->em()->clear();
            }
            foreach ($this->publicRoutes() as $route) {
                $this->api->anonymous()->get($route);
                self::assertStatus($status, $this->api, $set.' '.$route);
                // Même réponse pour un gestionnaire et un super-administrateur (SEC-25).
                foreach ([Actor::GE, Actor::SA, Actor::AN] as $actor) {
                    $this->actor($actor)->get($route);
                    self::assertStatus($status, $this->api, $set.' '.$actor.' '.$route);
                }
            }
        }
    }

    public function testAHiddenSessionAppearsNowhere(): void
    {
        $this->api->em()->getConnection()->executeStatement('UPDATE session SET visible = false WHERE id = :id', ['id' => $this->id('sessionA')]);
        $this->api->em()->clear();
        $routes = $this->publicRoutes();
        foreach (\array_slice($routes, 0, 3) as $route) {
            $this->api->anonymous()->get($route);
            self::assertStatus(200, $this->api);
            self::assertStringNotContainsString($this->id('sessionA'), $this->api->content(), $route);
        }
        $this->api->get($routes[3]);
        self::assertStatus(404, $this->api);
    }

    public function testADayFollowsTheEventTimezoneAndFilters(): void
    {
        // La séance de 14 h glisse à 23 h – 1 h : elle reste au jour 1 ; à 0 h 30 elle passe au jour 2.
        $connection = $this->api->em()->getConnection();
        $move = function (string $from, string $to) use ($connection): void {
            $connection->executeStatement('UPDATE session SET starts_at = :from, ends_at = :to WHERE id = :id', ['from' => $this->at($from), 'to' => $this->at($to), 'id' => $this->id('sessionOtherA')]);
            $this->api->em()->clear();
        };
        $days = function (): array {
            $found = [];
            foreach (['eventADay1', 'eventADay2'] as $day) {
                $this->api->anonymous()->get('/api/public/events/festival-a/sessions?day='.$this->id($day));
                if (\in_array($this->id('sessionOtherA'), array_column($this->api->members(), 'id'), true)) {
                    $found[] = $day;
                }
            }

            return $found;
        };
        $move('+11 hours', '+13 hours');
        self::assertSame(['eventADay1'], $days());
        $move('+750 minutes', '+13 hours');
        self::assertSame(['eventADay2'], $days());
        $move('+12 hours', '+13 hours');
        self::assertSame(['eventADay2'], $days(), 'Minuit pile appartient au jour qui commence.');

        $uri = '/api/public/events/festival-a/sessions?day='.$this->id('eventADay1');
        $ids = function (string $query) use ($uri): array {
            $this->api->anonymous()->get($uri.$query);
            self::assertStatus(200, $this->api, $query);

            return array_column($this->api->members(), 'id');
        };
        self::assertSame([$this->id('sessionA'), $this->id('sessionClosedA'), $this->id('sessionCancelledA')], $ids(''));
        self::assertSame([$this->id('sessionCancelledA')], $ids('&type=concert'));
        self::assertSame([$this->id('sessionA'), $this->id('sessionClosedA')], $ids('&available=true'));
        self::assertSame([$this->id('sessionA'), $this->id('sessionClosedA')], $ids('&search=ESTEREN'));
        self::assertSame([], $ids('&search=%25'), 'Un joker saisi est pris littéralement.');
        self::assertCount(3, $ids('&locationId='.$this->id('locationFloorA')));
        self::assertSame([], $ids('&locationId='.$this->id('locationRoomB')));
        $this->api->get('/api/public/events/festival-a/sessions?day=demain');
        self::assertStatus(422, $this->api);
    }

    public function testALocationShowsItsAncestorsWhenTheyDoNotTakeItAll(): void
    {
        $uri = '/api/public/events/festival-a/locations/'.$this->id('locationBoothA').'/sessions';
        // Les séances de la salle occupent tout l'emplacement : le stand n'a pas de programme propre.
        $this->api->anonymous()->get($uri);
        self::assertSame([], $this->api->members());

        $slot = $this->object('timeSlotA', TimeSlot::class);
        $slot->exclusive = false;
        $this->api->em()->flush();
        $this->api->anonymous()->get($uri);
        self::assertStringContainsString($this->id('sessionA'), $this->api->content());
        self::assertStringNotContainsString($this->id('sessionClosedA'), $this->api->content());

        $this->api->get('/api/public/events/festival-a/locations/'.$this->id('locationRoomB').'/sessions');
        self::assertStatus(404, $this->api);
    }

    public function testThePublicViewLeaksNothingInternal(): void
    {
        $this->api->anonymous()->get('/api/public/sessions/'.$this->id('sessionA'));
        $session = $this->api->json();
        self::assertSame([12, 10, false, true, ['Acteur AN', 'Acteur CO_HOST']], [$session['capacity'], $session['seatsLeft'], $session['full'], $session['registrationsOpen'], array_map(static fn (mixed $h): string => self::str($h), (array) $session['hosts'])]);
        foreach (['attendeeMessage', 'version', 'proposalId', 'activityId', 'timeSlotId', 'registrationCount'] as $internal) {
            self::assertArrayNotHasKey($internal, $session);
        }
        $this->api->get('/api/public/events/festival-a/locations');
        self::assertNotContains($this->id('locationInactiveA'), array_column($this->api->members(), 'id'));
        self::assertNotContains($this->id('locationRoomB'), array_column($this->api->members(), 'id'));
    }

    public function testCsvExportIsSafeAndLogged(): void
    {
        $this->api->em()->getConnection()->executeStatement("UPDATE session SET title = '=HYPERLINK(1)' WHERE id = :id", ['id' => $this->id('sessionA')]);
        $this->api->em()->clear();
        $uri = '/api/events/'.$this->id('eventA').'/exports/schedule';

        $this->actor()->download($uri.'?day='.$this->id('eventADay1'));
        self::assertStatus(200, $this->api);
        $headers = $this->api->client->getResponse()->headers;
        self::assertSame(['text/csv; charset=utf-8', 'attachment; filename="programme-festival-a.csv"', 'deny'], [strtolower((string) $headers->get('Content-Type')), $headers->get('Content-Disposition'), $headers->get('X-Offline-Cache')]);
        $lines = explode("\n", trim($this->api->content()));
        self::assertCount(5, $lines, 'En-tête et quatre séances du jour 1.');
        self::assertStringNotContainsString(',=HYPERLINK', $this->api->content());
        self::assertStringNotContainsString(';=HYPERLINK', $this->api->content());
        self::assertStringNotContainsString('@matrix.test', $this->api->content());
        self::assertSame(['event.schedule.exported'], $this->auditActions('eventA'));

        $this->actor(Actor::AN)->get($uri);
        self::assertStatus(404, $this->api);
    }
}

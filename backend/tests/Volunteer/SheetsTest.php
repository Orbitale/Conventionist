<?php

declare(strict_types=1);

namespace App\Tests\Volunteer;

use App\Entity\Event;
use App\Entity\EventManager;
use App\Tests\Security\Matrix\Actor;
use App\Tests\Security\Tooling\RateLimits;

/**
 * Fiches, décisions, contact et exports côté gestionnaire (BENO-05, BENO-08, BENO-09, BENO-12).
 */
final class SheetsTest extends VolunteerApiTestCase
{
    public function testManualSheetNeverRevealsNorAttachesAnAccount(): void
    {
        $url = '/api/events/'.$this->id('eventA').'/volunteers';
        $this->actor()->post($url, ['name' => 'Avec compte', 'email' => $this->user(Actor::PA_OTHER)->getEmail()]);
        self::assertStatus(201, $this->api);
        $known = $this->api->json();
        $this->api->post($url, ['name' => 'Avec compte', 'email' => 'inconnue@matrix.test']);
        $unknown = $this->api->json();
        self::assertSame(array_keys($known), array_keys($unknown));
        foreach (['status', 'origin', 'version'] as $field) {
            self::assertSame($known[$field], $unknown[$field]);
        }
        self::assertSame(0, $this->api->dbInt("SELECT COUNT(*) FROM volunteer WHERE origin = 'manager' AND user_id IS NOT NULL"));
        self::assertCount(2, $this->emails());

        // La même adresse peut avoir plusieurs fiches manuelles : elle n'occupe pas l'unicité.
        $this->api->post($url, ['name' => 'Encore', 'email' => 'inconnue@matrix.test']);
        self::assertStatus(201, $this->api);
    }

    public function testAManagerDoesNotReadNotesAboutThemselves(): void
    {
        $em = $this->api->em();
        $em->persist(new EventManager($this->object('eventA', Event::class), $this->user(Actor::BE_ASSIGNED), new \DateTimeImmutable()));
        $em->flush();

        $url = '/api/volunteers/'.$this->id('volunteerA');
        $this->actor()->get($url);
        self::assertSame('Note interne de volunteerA', $this->api->json()['internalNotes']);

        $this->actor(Actor::BE_ASSIGNED)->get($url);
        self::assertStatus(200, $this->api);
        self::assertArrayNotHasKey('internalNotes', $this->api->json());
        $this->api->get('/api/events/'.$this->id('eventA').'/volunteers?itemsPerPage=100');
        $rows = array_column($this->api->members(), null, 'id');
        self::assertArrayNotHasKey('internalNotes', $rows[$this->id('volunteerA')]);
        self::assertArrayHasKey('internalNotes', $rows[$this->id('volunteerUnassignedA')]);

        $body = ['name' => 'Moi', 'version' => 1];
        $this->api->put($url, $body + ['internalNotes' => 'Formidable']);
        self::assertViolation($this->api, 'internalNotes', 'internal_notes.own_sheet');
        $this->api->put($url, $body);
        self::assertStatus(200, $this->api);
        self::assertSame('Note interne de volunteerA', $this->column('volunteer', 'internal_notes', 'volunteerA'));
    }

    public function testFilters(): void
    {
        $names = ['volunteerA', 'volunteerUnassignedA', 'volunteerPendingA', 'volunteerDeclinedA', 'volunteerOfReA', 'volunteerOfTeamA2', 'volunteerLinkA', 'volunteerUnconfirmedA', 'volunteerUnconfirmedExpiredA', 'volunteerManualA'];
        $byId = [];
        foreach ($names as $name) {
            $byId[$this->id($name)] = $name;
        }
        $found = function (string $url) use ($byId): array {
            $this->actor()->get('/api/events/'.$this->id('eventA').$url);
            self::assertStatus(200, $this->api);
            $ids = array_map(static fn (array $row): string => $byId[self::str($row['id'])] ?? '?', $this->api->members());
            sort($ids);

            return $ids;
        };

        self::assertCount(\count($names), $found('/volunteers'));
        self::assertSame(['volunteerPendingA'], $found('/volunteers?status=pending'));
        self::assertSame(['volunteerOfTeamA2'], $found('/volunteers?teamId='.$this->id('teamA2')));
        self::assertSame(['volunteerA'], $found('/volunteers?postId='.$this->id('postNoTeamA')));
        self::assertSame(['volunteerA', 'volunteerLinkA', 'volunteerOfReA', 'volunteerOfTeamA2'], $found('/volunteers?unassigned=false'));
        self::assertSame(['volunteerManualA', 'volunteerUnassignedA'], $found('/volunteers?unassigned=true&status=accepted'));
        self::assertSame(['volunteerManualA'], $found('/volunteers?search=user%40matrix'));
        self::assertSame([], $found('/volunteers?search=%25'), 'Un joker de recherche est un caractère comme un autre.');
        self::assertSame(['volunteerA'], $found('/accepted-volunteers?postId='.$this->id('postNoTeamA')));
        self::assertSame([], $found('/accepted-volunteers?search=user%40matrix'), 'Pas de recherche par adresse dans la liste des responsables.');
        foreach (['/shift-assignments?current=true&teamId='.$this->id('teamA'), '/shift-wishes?status=pending&postId='.$this->id('postA'), '/volunteer-requests?status=open', '/volunteer-shifts?sessionId='.$this->id('sessionA')] as $url) {
            $this->actor()->get('/api/events/'.$this->id('eventA').$url);
            self::assertStatus(200, $this->api);
            self::assertNotEmpty($this->api->members(), $url);
        }
    }

    /**
     * BENO-05 : le message d'acceptation est facultatif ; il se lit dans « Mon bénévolat » et dans
     * l'e-mail d'un compte, jamais dans l'e-mail d'une personne sans compte (SEC-29).
     */
    public function testAcceptingWithAMessage(): void
    {
        $id = $this->id('volunteerPendingA');
        $this->actor()->post('/api/volunteers/'.$id.'/accept', ['version' => 1, 'message' => 'Rendez-vous samedi à 9 h.']);
        self::assertStatus(200, $this->api);
        self::assertSame('accepted', $this->api->json()['status']);
        self::assertStringContainsString('Rendez-vous samedi à 9 h.', (string) $this->emails()[0]->getTextBody());

        $this->actor(Actor::BE_PENDING)->get('/api/me/volunteering/'.$id);
        self::assertSame('Rendez-vous samedi à 9 h.', $this->api->json()['decisionMessage']);

        $this->set('volunteer', 'volunteerLinkA', ['status' => 'pending']);
        $this->actor()->post('/api/volunteers/'.$this->id('volunteerLinkA').'/accept', ['version' => 1, 'message' => 'Texte libre réservé au lien.']);
        self::assertStatus(200, $this->api);
        foreach ($this->emails() as $email) {
            self::assertStringNotContainsString('Texte libre', (string) $email->getTextBody());
        }
    }

    public function testDecliningAnAssignedVolunteerNeedsConfirmation(): void
    {
        $url = '/api/volunteers/'.$this->id('volunteerA').'/decline';
        $this->actor()->post($url, ['version' => 1]);
        self::assertConflict($this->api, 'confirmation_required');
        self::assertSame([$this->id('assignmentA')], array_column(self::problemRows($this->api, 'assignments'), 'assignmentId'));
        $this->api->post($url, ['version' => 1, 'confirm' => true, 'message' => 'Équipe complète']);
        self::assertStatus(200, $this->api);
        self::assertSame(['removed', 'done'], [$this->column('shift_assignment', 'status', 'assignmentA'), $this->column('shift_assignment', 'status', 'assignmentPastA')]);
        self::assertCount(1, $this->emails());
        self::assertStringContainsString('Équipe complète', (string) $this->emails()[0]->getTextBody());
        $this->api->post($url, ['version' => 2, 'confirm' => true]);
        self::assertConflict($this->api, 'invalid_state');
        // La personne lit le motif en entier dans son espace, pas seulement dans l'e-mail.
        $this->actor(Actor::BE_ASSIGNED)->get('/api/me/volunteering/'.$this->id('volunteerA'));
        self::assertSame('Équipe complète', $this->api->json()['decisionMessage'] ?? null);
    }

    public function testDeletion(): void
    {
        $this->actor()->delete('/api/volunteers/'.$this->id('volunteerA'));
        self::assertConflict($this->api, 'has_dependents');
        $this->api->delete('/api/volunteers/'.$this->id('volunteerManualA'));
        self::assertStatus(204, $this->api);
        self::assertStatus(400, $this->link('view', ['token' => $this->token('volunteerManualToken')]));
        self::assertContains('volunteer.sheet.deleted', $this->auditActions('eventA'));
    }

    public function testChangingTheAddressRevokesOldLinks(): void
    {
        $this->actor()->put('/api/volunteers/'.$this->id('volunteerLinkA'), ['name' => 'Sans compte', 'version' => 1, 'email' => 'nouvelle@matrix.test']);
        self::assertStatus(200, $this->api);
        self::assertStatus(400, $this->link('view', ['token' => $this->token('volunteerManageToken')]));
        $token = $this->tokenMailedTo('nouvelle@matrix.test', 'link/volunteering');
        self::assertStatus(200, $this->link('view', ['token' => $token]));

        $this->actor()->put('/api/volunteers/'.$this->id('volunteerA'), ['name' => 'Avec compte', 'version' => 1, 'email' => 'autre@matrix.test']);
        self::assertViolation($this->api, 'email', 'email.account_managed');
    }

    public function testContactIsAuditedAndNeverCached(): void
    {
        $this->actor(Actor::RE)->get('/api/volunteers/'.$this->id('volunteerA').'/contact');
        self::assertStatus(200, $this->api);
        self::assertSame('deny', $this->api->client->getResponse()->headers->get('X-Offline-Cache'));
        self::assertContains('volunteer.contact.read', $this->auditActions('eventA'), implode(', ', $this->auditActions('eventA')));
        $log = $this->api->dbString("SELECT data FROM audit_log WHERE action = 'volunteer.contact.read'");
        self::assertStringNotContainsString('@', $log, 'Le journal ne recopie pas le contact.');

        $this->actor(Actor::GE)->get('/api/events/'.$this->id('eventA').'/volunteers');
        self::assertSame('deny', $this->api->client->getResponse()->headers->get('X-Offline-Cache'));
    }

    public function testExports(): void
    {
        $this->set('volunteer', 'volunteerManualA', ['name' => '=HYPERLINK("http://x.invalid")', 'phone' => '+33 6']);
        $url = '/api/events/'.$this->id('eventA').'/exports/';
        $this->actor()->get($url.'volunteers');
        self::assertStatus(200, $this->api);
        $headers = $this->api->client->getResponse()->headers;
        self::assertStringStartsWith('text/csv', (string) $headers->get('Content-Type'));
        self::assertSame(['deny', 'nosniff'], [$headers->get('X-Offline-Cache'), $headers->get('X-Content-Type-Options')]);
        self::assertStringContainsString('no-store', (string) $headers->get('Cache-Control'));
        $csv = $this->api->content();
        self::assertStringContainsString("'=HYPERLINK", $csv);
        self::assertStringContainsString("'+33 6", $csv);
        self::assertStringNotContainsString('Note interne', $csv);
        self::assertStringNotContainsString('Bénévole sans compte B', $csv, 'Rien d\'un autre évènement.');

        foreach (['volunteer', 'post'] as $groupBy) {
            $this->api->get($url.'volunteer-planning?groupBy='.$groupBy);
            self::assertStatus(200, $this->api);
            self::assertStringContainsString('Accueil du public', $this->api->content());
            self::assertStringNotContainsString('@matrix.test', $this->api->content());
        }
        self::assertSame(['volunteer.sheets.exported', 'volunteer.planning.exported', 'volunteer.planning.exported'], $this->auditActions('eventA'));
    }

    public function testExportsAreLimitedPerAccount(): void
    {
        RateLimits::enable(static::getContainer(), 'export_account');
        $api = $this->actor();
        for ($i = 0; $i < RateLimits::limit('export_account'); ++$i) {
            $api->get('/api/events/'.$this->id('eventA').'/exports/volunteers');
            self::assertStatus(200, $api);
        }
        $api->get('/api/events/'.$this->id('eventA').'/exports/volunteer-planning?groupBy=post');
        self::assertStatus(429, $api);
    }
}

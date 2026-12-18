<?php

declare(strict_types=1);

namespace App\Tests\Badge;

use App\Account\Deletion\AccountDeletion;
use App\Badge\GenerationSlots;
use App\Domain\Event\EventAnonymizer;
use App\Entity\BadgeEntry;
use App\Entity\BadgeType;
use App\Entity\Enum\AssignmentOrigin;
use App\Entity\Enum\AssignmentStatus;
use App\Entity\Enum\BadgeEntrySource;
use App\Entity\Enum\SessionStatus;
use App\Entity\Enum\StoredFilePurpose;
use App\Entity\Enum\VolunteerStatus;
use App\Entity\Event;
use App\Entity\Session;
use App\Entity\ShiftAssignment;
use App\Entity\StoredFile;
use App\Entity\Volunteer;
use App\Entity\VolunteerPost;
use App\Entity\VolunteerShift;
use App\Entity\VolunteerTeam;
use App\Tests\Security\Matrix\Actor;
use App\Tests\Security\Tooling\ApiTester;
use App\Tests\Security\Tooling\RateLimits;
use App\Tests\Security\Tooling\Services;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Lock\LockFactory;

final class BadgeApiTest extends BadgeApiTestCase
{
    // ---- Types et modèles ----

    public function testANewEventHasItsTwoProvidedTypes(): void
    {
        $api = $this->actor(Actor::AD_GL);
        $api->post('/api/events', ['venueId' => $this->id('venueA'), 'name' => 'Nouveau festival', 'startsAt' => $this->id('newEventStartsAt'), 'endsAt' => $this->id('newEventEndsAt'), 'timezone' => 'Europe/Paris']);
        self::assertStatus(201, $api);
        $api->get('/api/events/'.self::str($api->json()['id']).'/badge-types');

        self::assertStatus(200, $api);
        self::assertSame([['volunteer', 'BÉNÉVOLE', 0], ['host', 'ANIMATEUR', 0]], array_map(static fn (array $t): array => [$t['kind'], $t['printedLabel'], $t['entryCount']], $api->members()));
    }

    public function testProvidedTypesAreEditableButNotRemovableNorFilledByHand(): void
    {
        $api = $this->actor();
        $uri = '/api/badge-types/'.$this->id('badgeTypeVolunteerA');
        $api->put($uri, ['name' => 'Équipe', 'printedLabel' => 'VOLONTAIRE', 'color' => '#AA3377', 'format' => 'a6', 'version' => 1]);
        self::assertStatus(200, $api);
        self::assertSame(['volunteer', '#aa3377', 'a6', 2], [$api->json()['kind'], $api->json()['color'], $api->json()['format'], $api->json()['version']]);

        $api->delete($uri);
        self::assertConflict($api, 'provided_type');
        $api->post($uri.'/entries/add', ['entries' => [['name' => 'Zoé']]]);
        self::assertConflict($api, 'provided_type');
        $api->post($uri.'/entries/from-source', ['source' => 'managers']);
        self::assertConflict($api, 'provided_type');
        $api->upload($uri.'/entries/import', 'text:Zoé');
        self::assertConflict($api, 'provided_type');
    }

    public function testStaleVersion(): void
    {
        $api = $this->actor();
        $body = ['name' => 'Staff', 'printedLabel' => 'STAFF', 'color' => '#000000', 'version' => 1];
        $api->put('/api/badge-types/'.$this->id('badgeTypeA'), $body);
        $api->put('/api/badge-types/'.$this->id('badgeTypeA'), $body);
        self::assertConflict($api, 'stale_object');
        self::assertSame(2, $api->json()['currentVersion'] ?? null);

        $api->put('/api/badge-entries/'.$this->id('badgeEntryA'), ['name' => 'Zoé', 'version' => 7]);
        self::assertConflict($api, 'stale_object');
    }

    public function testInvalidModel(): void
    {
        $api = $this->actor();
        $uri = '/api/events/'.$this->id('eventA').'/badge-types';
        $valid = ['name' => 'Presse', 'printedLabel' => 'PRESSE', 'color' => '#aa3377'];
        foreach ([
            ['name', '   ', 'name.blank'],
            ['printedLabel', "STA\u{202E}FF", 'name.forbidden'],
            ['color', 'red', 'color.invalid'],
        ] as [$property, $value, $code]) {
            $api->post($uri, [$property => $value] + $valid);
            self::assertStatus(422, $api);
            self::assertStringContainsString($property, $api->content());
            if ('   ' !== $value) {
                self::assertViolation($api, $property, $code);
            }
        }
    }

    /**
     * SEC-07 : le logo vient des fichiers de badge du même évènement, de nulle part ailleurs.
     */
    public function testLogoBelongsToTheEvent(): void
    {
        $api = $this->actor();
        $body = ['name' => 'Presse', 'printedLabel' => 'PRESSE', 'color' => '#aa3377'];
        $uri = '/api/events/'.$this->id('eventA').'/badge-types';
        $foreign = new StoredFile(sha1('logo-b'), StoredFilePurpose::BadgeLogo, 'image/png', 1, 1, 1, $this->world->now());
        $foreign->event = $this->object('eventB', Event::class);
        $this->api->em()->persist($foreign);
        $this->api->em()->flush();
        foreach ([$foreign->id->toRfc4122(), $this->id('eventCoverA'), '0199f0f0-0000-7000-8000-000000000000'] as $logo) {
            $api->post($uri, ['logoId' => $logo] + $body);
            self::assertViolation($api, 'logoId', 'file.unknown');
        }

        $api->upload('/api/events/'.$this->id('eventA').'/files?purpose=badge_logo', 'png:300x100');
        self::assertStatus(201, $api);
        $logo = self::str($api->json()['id']);
        $api->post($uri, ['logoId' => $logo] + $body);
        self::assertStatus(201, $api);
        self::assertSame($logo, $api->json()['logoId']);
        $type = self::str($api->json()['id']);

        // La copie partage le logo : il ne disparaît qu'avec le dernier type qui s'en sert.
        $api->post('/api/badge-types/'.$type.'/duplicate', ['name' => 'Presse 2']);
        self::assertStatus(201, $api);
        $copy = self::str($api->json()['id']);
        self::assertSame($logo, $api->json()['logoId']);
        $this->pdf($api, $copy, 'blank-pdf', ['count' => 2]);
        $api->delete('/api/badge-types/'.$type);
        self::assertStatus(204, $api);
        self::assertSame(1, $this->api->dbInt('SELECT COUNT(*) FROM stored_file WHERE id = :id', ['id' => $logo]));
        $api->put('/api/badge-types/'.$copy, $body + ['version' => 1]);
        self::assertStatus(200, $api);
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM stored_file WHERE id = :id', ['id' => $logo]));
    }

    public function testDuplicateIsAFreeList(): void
    {
        $api = $this->actor();
        $source = $this->id('badgeTypeVolunteerA');
        $this->refresh($api, $source, $this->accepted());
        $this->setVolunteerStatus('volunteerUnassignedA', VolunteerStatus::Withdrawn);
        $this->refresh($api, $source, 0, 1);

        $api->post('/api/badge-types/'.$source.'/duplicate', ['name' => 'Copie']);
        self::assertStatus(201, $api);
        self::assertSame(['custom', $this->accepted(), 'BÉNÉVOLE'], [$api->json()['kind'], $api->json()['entryCount'], $api->json()['printedLabel']]);
    }

    // ---- Types fournis : recalcul (BADGE-02) ----

    public function testVolunteersFollowTheirApplications(): void
    {
        $api = $this->actor();
        $type = $this->id('badgeTypeVolunteerA');
        $this->assign('volunteerA', 'Buvette', 1);
        $this->assign('volunteerA', 'Accueil', 90);
        $this->refresh($api, $type, $this->accepted());
        $this->refresh($api, $type, 0);
        $rows = $this->entries($api, $type);
        self::assertSame([], array_filter($rows, static fn (array $row): bool => 'automatic' !== $row['source']));
        $assigned = $this->row($rows, $this->object('volunteerA', Volunteer::class)->name);
        self::assertSame('Accueil', $assigned['secondaryLine'] ?? null, 'L\'équipe où la personne passe le plus de temps.');

        // Retouche, puis plus éligible : marquée, ni supprimée ni écrasée ; de retour : démarquée.
        $api->put('/api/badge-entries/'.self::str($assigned['id']), ['name' => 'Zoé la Grande', 'secondaryLine' => 'Chef de rang', 'version' => 1]);
        self::assertStatus(200, $api);
        $this->setVolunteerStatus('volunteerA', VolunteerStatus::Withdrawn);
        $this->refresh($api, $type, 0, 1);
        $this->refresh($api, $type, 0, 0);
        $flagged = $this->entries($api, $type, '?flag=to_remove');
        self::assertSame([['Zoé la Grande', 'Chef de rang']], array_map(static fn (array $e): array => [$e['name'], $e['secondaryLine'] ?? null], $flagged));
        $this->setVolunteerStatus('volunteerA', VolunteerStatus::Accepted);
        $this->refresh($api, $type, 0);
        self::assertSame([], $this->entries($api, $type, '?flag=to_remove'));
        self::assertSame('Chef de rang', $this->row($this->entries($api, $type), 'Zoé la Grande')['secondaryLine'] ?? null);
    }

    public function testHostsAreAccountsAndFreeTextNamesOfPlannedSessions(): void
    {
        $api = $this->actor();
        $type = $this->id('badgeTypeHostA');
        // AN et CO_HOST (deux séances, une entrée chacun), AN_OTHER, et le nom en texte libre.
        $this->refresh($api, $type, $this->hosts());
        $rows = $this->entries($api, $type);
        self::assertSame('Cérémonie d\'ouverture', $this->row($rows, 'L\'équipe du festival')['secondaryLine'] ?? null);
        self::assertSame('Tournoi de belote', $this->row($rows, $this->user(Actor::AN_OTHER)->getDisplayName())['secondaryLine'] ?? null);

        $em = $this->api->em();
        $session = $this->object('sessionOtherA', Session::class);
        $em->getConnection()->update('session', ['status' => SessionStatus::Cancelled->value], ['id' => $session->id->toRfc4122()]);
        $em->clear();
        $this->refresh($api, $type, 0, 1);
        self::assertSame([$this->user(Actor::AN_OTHER)->getDisplayName()], array_column($this->entries($api, $type, '?flag=to_remove'), 'name'));
    }

    /**
     * BEN-05 : un nom changé après acceptation est repris et « à vérifier » ; enregistrer vérifie.
     */
    public function testRenamedPersonIsToVerify(): void
    {
        $api = $this->actor();
        $type = $this->id('badgeTypeVolunteerA');
        $this->refresh($api, $type, $this->accepted());
        $em = $this->api->em();
        $volunteer = $em->find(Volunteer::class, $this->id('volunteerA'));
        self::assertNotNull($volunteer);
        $volunteer->name = 'Nouveau Nom';
        $em->flush();

        $rows = $this->entries($api, $type, '?flag=to_verify');
        self::assertSame(['Nouveau Nom'], array_column($rows, 'name'));
        $api->put('/api/badge-entries/'.self::str($rows[0]['id']), ['name' => 'Nom Choisi', 'version' => $rows[0]['version']]);
        self::assertStatus(200, $api);
        self::assertFalse($api->json()['toVerify']);

        // Un nom choisi par le gestionnaire n'est plus remplacé, seulement signalé.
        $volunteer = $em->find(Volunteer::class, $this->id('volunteerA'));
        self::assertNotNull($volunteer);
        $volunteer->name = 'Encore Un Autre';
        $em->flush();
        self::assertSame(['Nom Choisi'], array_column($this->entries($api, $type, '?flag=to_verify'), 'name'));
    }

    public function testReadingChangesNothing(): void
    {
        $api = $this->actor();
        self::assertSame([], $this->entries($api, $this->id('badgeTypeVolunteerA')));
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM badge_entry WHERE badge_type_id = :id', ['id' => $this->id('badgeTypeVolunteerA')]));
    }

    // ---- Listes libres (BADGE-03) ----

    public function testListIsSortedSearchedAndPaged(): void
    {
        $api = $this->actor();
        $type = $this->id('badgeTypeA');
        $api->post('/api/badge-types/'.$type.'/entries/add', ['entries' => [['name' => 'Eric Petit'], ['name' => "  Zoe\u{0301}   Ÿann ", 'secondaryLine' => '  '], ['name' => 'émile Grand']]]);
        self::assertStatus(200, $api);
        self::assertSame(['added' => 3, 'removed' => 0, 'flagged' => 0], array_intersect_key($api->json(), ['added' => 0, 'removed' => 0, 'flagged' => 0]));

        self::assertSame(['Camille Durand', 'Camille Durand', 'Élodie Zola', 'émile Grand', 'Eric Petit', 'Zoé Ÿann'], array_column($this->entries($api, $type), 'name'));
        self::assertSame(['Zoé Ÿann'], array_column($this->entries($api, $type, '?search=ZOE%20y'), 'name'));
        self::assertSame(['Élodie Zola'], array_column($this->entries($api, $type, '?search=regie'), 'name'));
        self::assertCount(2, $this->entries($api, $type, '?itemsPerPage=2&page=2'));
    }

    public function testDeduplicate(): void
    {
        $api = $this->actor();
        $type = $this->id('badgeTypeA');
        $api->post('/api/badge-types/'.$type.'/entries/deduplicate');
        self::assertStatus(200, $api);
        self::assertSame(1, $api->json()['removed']);
        self::assertSame([['Camille Durand', 'Direction'], ['Élodie Zola', 'Régie']], array_map(static fn (array $e): array => [$e['name'], $e['secondaryLine'] ?? null], $this->entries($api, $type)));
    }

    public function testAddFromSources(): void
    {
        $api = $this->actor();
        $type = $this->id('badgeTypeA');
        $uri = '/api/badge-types/'.$type.'/entries/from-source';
        $post = $this->assign('volunteerA', 'Buvette', 2);
        $team = $post->team?->id->toRfc4122();

        foreach ([[['source' => 'volunteers', 'teamId' => $team], 1], [['source' => 'volunteers', 'postId' => $post->id->toRfc4122()], 0], [['source' => 'volunteers'], $this->accepted() - 1], [['source' => 'hosts'], $this->hosts()]] as [$body, $added]) {
            $api->post($uri, $body);
            self::assertStatus(200, $api);
            self::assertSame($added, $api->json()['added'], json_encode($body, \JSON_THROW_ON_ERROR));
        }
        $api->post($uri, ['source' => 'managers']);
        self::assertStatus(200, $api);
        self::assertGreaterThanOrEqual(2, $api->json()['added']);
        self::assertSame('manual', $this->row($this->entries($api, $type), $this->object('volunteerA', Volunteer::class)->name)['source']);

        // SEC-07 : équipe et poste d'un autre évènement.
        $em = $this->api->em();
        $foreign = new VolunteerPost($em->getReference(Event::class, $this->object('eventB', Event::class)->id) ?? self::fail(), 'Poste B');
        $em->persist($foreign);
        $em->flush();
        $api->post($uri, ['source' => 'volunteers', 'teamId' => $this->id('teamB')]);
        self::assertViolation($api, 'teamId', 'team.unknown');
        $api->post($uri, ['source' => 'volunteers', 'postId' => $foreign->id->toRfc4122()]);
        self::assertViolation($api, 'postId', 'post.unknown');
        $api->post($uri, ['source' => 'hosts', 'teamId' => $team]);
        self::assertViolation($api, 'teamId', 'filter.volunteers_only');
    }

    public function testImport(): void
    {
        $api = $this->actor();
        $type = $this->id('badgeTypeA');
        $uri = '/api/badge-types/'.$type.'/entries/import';
        $api->upload($uri, "text:\u{FEFF}Nom;Fonction\nZoé Ÿann-Noëlle Œuvrard;Presse locale\n<b>Sacha</b>;\n");
        self::assertStatus(200, $api);
        self::assertSame(2, $api->json()['added']);
        self::assertSame('Presse locale', $this->row($this->entries($api, $type), 'Zoé Ÿann-Noëlle Œuvrard')['secondaryLine'] ?? null);
        self::assertSame('<b>Sacha</b>', $this->row($this->entries($api, $type), '<b>Sacha</b>')['name']);
        self::assertContains('badge.entries.imported', $this->auditActions('eventA'));

        // Tout ou rien, avec le rapport des lignes en cause.
        $api->upload($uri, "text:Lou\n;Sans nom\na;b;c\n");
        self::assertStatus(422, $api);
        $json = $api->json();
        self::assertSame('validation_failed', $api->code());
        self::assertSame([['file.lines[2].name', 2, 'name.blank'], ['file.lines[3]', 3, 'csv.too_many_columns']], array_map(static fn (array $v): array => [$v['propertyPath'], $v['line'] ?? null, $v['code']], self::rows($json['violations'] ?? null)));
        self::assertCount(5, $this->entries($api, $type));

        $api->upload($uri, 'bytes:'.base64_encode("Zo\xE9"));
        self::assertViolation($api, 'file', 'csv.not_utf8');
        $api->upload($uri, 'text:Zoé', 'autre');
        self::assertViolation($api, 'file', 'file.missing');
    }

    public function testImportIsRateLimited(): void
    {
        RateLimits::enable(static::getContainer(), 'csv_import_account');
        $api = $this->actor();
        $status = 200;
        for ($i = 0; $i < 200 && 200 === $status; ++$i) {
            $status = $api->upload('/api/badge-types/'.$this->id('badgeTypeA').'/entries/import', 'text:Zoé')->getStatusCode();
        }
        self::assertSame(429, $status);
    }

    // ---- PDF (BADGE-05, BADGE-06, SEC-16) ----

    public function testWholeTypeIsPrintedInListOrder(): void
    {
        $api = $this->actor();
        $pdf = $this->pdf($api, $this->id('badgeTypeA'), 'pdf', []);

        self::assertSame(['pages' => 1, 'a4' => true], PdfInspector::info($pdf));
        $text = PdfInspector::text($pdf);
        self::assertSame(2, substr_count($text, 'Camille Durand'));
        self::assertStringContainsString('Élodie Zola', $text);
        self::assertSame(3, substr_count($text, 'STAFF'));
        self::assertSame(3, $this->api->dbInt('SELECT COUNT(*) FROM badge_entry WHERE badge_type_id = :id AND last_generated_at IS NOT NULL AND version = 1', ['id' => $this->id('badgeTypeA')]));

        $data = $this->api->em()->getConnection()->fetchOne("SELECT data FROM audit_log WHERE action = 'badge.pdf.generated' AND scope_id = :id", ['id' => $this->id('eventA')]);
        self::assertIsString($data);
        self::assertEquals(['type' => 'Staff', 'count' => 3, 'blank' => false, 'selection' => false, 'format' => 'card_86x54'], json_decode($data, true, flags: \JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('Camille', $data);
    }

    public function testProvidedTypeIsRefreshedFirstAndSkipsEntriesToRemove(): void
    {
        $api = $this->actor();
        $type = $this->id('badgeTypeVolunteerA');
        $gone = $this->object('volunteerUnassignedA', Volunteer::class)->name;
        self::assertStringContainsString($gone, PdfInspector::text($this->pdf($api, $type, 'pdf', [])));
        $id = self::str($this->row($this->entries($api, $type), $gone)['id']);
        $this->setVolunteerStatus('volunteerUnassignedA', VolunteerStatus::Withdrawn);

        self::assertStringNotContainsString($gone, PdfInspector::text($this->pdf($api, $type, 'pdf', [])));
        self::assertStringContainsString($gone, PdfInspector::text($this->pdf($api, $type, 'pdf', ['entryIds' => [$id, $id]])), 'Demandée expressément.');
    }

    /**
     * SEC-07 : une entrée d'un autre type ou d'un autre évènement ne s'imprime pas ici.
     */
    public function testForeignEntriesAreRefused(): void
    {
        $api = $this->actor();
        $uri = '/api/badge-types/'.$this->id('badgeTypeA').'/pdf';
        foreach ([$this->id('badgeEntryB'), '0199f0f0-0000-7000-8000-000000000000'] as $id) {
            $this->generate($api, $uri, ['entryIds' => [$this->id('badgeEntryA'), $id]]);
            self::assertViolation($api, 'entryIds', 'badge_entry.unknown');
        }
        $this->generate($api, '/api/badge-types/'.$this->id('badgeTypeHostA').'/pdf', ['entryIds' => [$this->id('badgeEntryA')]]);
        self::assertViolation($api, 'entryIds', 'badge_entry.unknown');
        self::assertNotContains('badge.pdf.generated', $this->auditActions('eventA'));
    }

    public function testNothingToPrint(): void
    {
        $api = $this->actor();
        $api->post('/api/events/'.$this->id('eventA').'/badge-types', ['name' => 'Vide', 'printedLabel' => 'VIDE', 'color' => '#aa3377']);
        $this->generate($api, '/api/badge-types/'.self::str($api->json()['id']).'/pdf', []);
        self::assertViolation($api, 'entryIds', 'badge.no_entries');
    }

    public function testBadgeLimit(): void
    {
        $api = $this->actor();
        $em = $this->api->em();
        $type = $em->find(BadgeType::class, $this->id('badgeTypeA'));
        self::assertNotNull($type);
        for ($i = 0; $i < 498; ++$i) {
            $em->persist(new BadgeEntry($type, BadgeEntrySource::Manual, 'Personne '.$i, $this->world->now()));
        }
        $em->flush();
        $this->generate($api, '/api/badge-types/'.$this->id('badgeTypeA').'/pdf', []);
        self::assertConflict($api, 'badge_limit');
        self::assertSame([500, 501], [$api->json()['limit'] ?? null, $api->json()['count'] ?? null]);

        $api->delete('/api/badge-entries/'.$this->id('badgeEntryA'));
        self::assertStatus(204, $api);
        self::assertSame(50, PdfInspector::info($this->pdf($api, $this->id('badgeTypeA'), 'pdf', []))['pages']);
    }

    #[DataProvider('counts')]
    public function testBlankCount(int $count, int $status): void
    {
        $api = $this->actor();
        $this->generate($api, '/api/badge-types/'.$this->id('badgeTypeA').'/blank-pdf', ['count' => $count]);
        self::assertStatus($status, $api);
        if (200 === $status) {
            self::assertSame((int) ceil($count / 10), PdfInspector::info($api->content())['pages']);
        }
    }

    /**
     * @return iterable<array{int, int}>
     */
    public static function counts(): iterable
    {
        yield [0, 422];
        yield [1, 200];
        yield [500, 200];
        yield [501, 422];
    }

    public function testThirdSimultaneousGenerationIsRefused(): void
    {
        $slots = Services::get(static::getContainer(), GenerationSlots::class);
        $factory = Services::get(static::getContainer(), LockFactory::class);
        $locks = array_map(static fn (int $slot) => $factory->createLock($slots->key($slot)), [1, 2]);
        $api = $this->actor();
        $uri = '/api/badge-types/'.$this->id('badgeTypeA').'/blank-pdf';

        self::assertTrue($locks[0]->acquire());
        $this->generate($api, $uri, ['count' => 1]);
        self::assertStatus(200, $api);

        self::assertTrue($locks[1]->acquire());
        try {
            $this->generate($api, $uri, ['count' => 1]);
            self::assertConflict($api, 'generation_busy');
        } finally {
            $locks[0]->release();
            $locks[1]->release();
        }
        $this->generate($api, $uri, ['count' => 1]);
        self::assertStatus(200, $api);
    }

    public function testGenerationIsRateLimited(): void
    {
        RateLimits::enable(static::getContainer(), 'pdf_account');
        $api = $this->actor();
        $status = 200;
        for ($i = 0; $i < 100 && 200 === $status; ++$i) {
            $status = $this->generate($api, '/api/badge-types/'.$this->id('badgeTypeA').'/blank-pdf', ['count' => 1])->getStatusCode();
        }
        self::assertSame(429, $status);
    }

    // ---- Données personnelles ----

    public function testAccountDeletionRemovesItsBadges(): void
    {
        $api = $this->actor();
        $accepted = $this->accepted();
        $this->refresh($api, $this->id('badgeTypeVolunteerA'), $accepted);
        $volunteer = $this->user(Actor::BE_ASSIGNED);
        $name = $this->object('volunteerA', Volunteer::class)->name;
        $user = $this->api->em()->find($volunteer::class, $volunteer->getId());
        self::assertNotNull($user);
        Services::get(static::getContainer(), AccountDeletion::class)->delete($user);

        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM badge_entry WHERE name = :name', ['name' => $name]));
        self::assertSame($accepted - 1, $this->entryCount($api, 'badgeTypeVolunteerA'));
    }

    public function testEventAnonymizationEmptiesItsLists(): void
    {
        $event = $this->api->em()->find(Event::class, $this->object('eventA', Event::class)->id);
        self::assertNotNull($event);
        Services::get(static::getContainer(), EventAnonymizer::class)->anonymize($event, $this->world->now());
        $this->api->em()->flush();

        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM badge_entry e JOIN badge_type t ON t.id = e.badge_type_id WHERE t.event_id = :id', ['id' => $this->id('eventA')]));
        self::assertSame(3, $this->api->dbInt('SELECT COUNT(*) FROM badge_entry e JOIN badge_type t ON t.id = e.badge_type_id WHERE t.event_id = :id', ['id' => $this->id('eventB')]));
    }

    // ---- Outils ----

    private function accepted(): int
    {
        return $this->api->dbInt("SELECT COUNT(*) FROM volunteer WHERE event_id = :id AND status = 'accepted'", ['id' => $this->id('eventA')]);
    }

    /**
     * Personnes attendues : comptes animateurs distincts, et activités de l'organisation programmées.
     */
    private function hosts(): int
    {
        return $this->api->dbInt("SELECT COUNT(DISTINCT COALESCE(h.user_id, s.activity_id)) FROM session_host h JOIN session s ON s.id = h.session_id WHERE s.event_id = :id AND s.status = 'planned'", ['id' => $this->id('eventA')]);
    }

    private function entryCount(ApiTester $api, string $type): int
    {
        $api->get('/api/events/'.$this->id('eventA').'/badge-types');
        self::assertStatus(200, $api);
        $row = array_find(self::rows($api->members()), fn (array $row): bool => $this->id($type) === $row['id']);
        self::assertIsInt($row['entryCount'] ?? null);

        return $row['entryCount'];
    }

    private function refresh(ApiTester $api, string $type, int $added, int $flagged = 0): void
    {
        $api->post('/api/badge-types/'.$type.'/refresh');
        self::assertStatus(200, $api);
        self::assertSame([$added, $flagged], [$api->json()['added'], $api->json()['flagged']]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function entries(ApiTester $api, string $type, string $query = ''): array
    {
        $api->get('/api/badge-types/'.$type.'/entries'.$query);
        self::assertStatus(200, $api);

        return self::rows($api->members());
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, mixed>
     */
    private function row(array $rows, string $name): array
    {
        return array_find($rows, static fn (array $row): bool => $name === $row['name']) ?? self::fail(\sprintf('« %s » absent de %s', $name, json_encode($rows, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE)));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function generate(ApiTester $api, string $uri, array $body): \Symfony\Component\HttpFoundation\Response
    {
        return $api->request('POST', $uri, $body, ['Accept' => 'application/pdf']);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function pdf(ApiTester $api, string $type, string $operation, array $body): string
    {
        $response = $this->generate($api, '/api/badge-types/'.$type.'/'.$operation, $body);
        self::assertStatus(200, $api);
        self::assertSame('application/pdf', $response->headers->get('Content-Type'));
        self::assertSame('deny', $response->headers->get('X-Offline-Cache'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertMatchesRegularExpression('/^attachment; filename="badges-[a-z0-9-]+\.pdf"$/', (string) $response->headers->get('Content-Disposition'));
        self::assertStringStartsWith('%PDF-', $api->content());

        return $api->content();
    }

    private function setVolunteerStatus(string $volunteer, VolunteerStatus $status): void
    {
        $this->api->em()->getConnection()->update('volunteer', ['status' => $status->value], ['id' => $this->id($volunteer)]);
        $this->api->em()->clear();
    }

    private function assign(string $volunteer, string $team, int $hours): VolunteerPost
    {
        $em = $this->api->em();
        $event = $em->find(Event::class, $this->object('eventA', Event::class)->id);
        $person = $em->find(Volunteer::class, $this->id($volunteer));
        self::assertNotNull($event);
        self::assertNotNull($person);
        $group = new VolunteerTeam($event, $team, '#123456');
        $post = new VolunteerPost($event, 'Poste '.$team);
        $post->team = $group;
        $shift = new VolunteerShift($post, $event, $event->startsAt, $event->startsAt->modify('+'.$hours.' hours'));
        $assignment = new ShiftAssignment($shift, $person, AssignmentOrigin::Manager, $this->world->now());
        $assignment->status = AssignmentStatus::Assigned;
        array_map($em->persist(...), [$group, $post, $shift, $assignment]);
        $em->flush();

        return $post;
    }
}

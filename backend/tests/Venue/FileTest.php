<?php

declare(strict_types=1);

namespace App\Tests\Venue;

use App\Account\Instance\InstanceSettingsStore;
use App\Domain\File\FileStorage;
use App\Domain\File\StoredFiles;
use App\Entity\Enum\EventStatus;
use App\Entity\Enum\StoredFilePurpose;
use App\Entity\Event;
use App\Entity\InstanceSettings;
use App\Entity\StoredFile;
use App\Tests\Security\Matrix\Actor;
use App\Tests\Security\Tooling\UploadFixtures;

/**
 * SEC-10 : envoi (type réel, taille, réencodage, quota) et lecture contrôlée des fichiers.
 */
final class FileTest extends VenueApiTestCase
{
    /** @var list<string> noms de stockage créés par le test (le répertoire de stockage est hors transaction) */
    private array $created = [];

    protected function tearDown(): void
    {
        $storage = static::getContainer()->get(FileStorage::class);
        foreach ($this->api->em()->getConnection()->fetchFirstColumn('SELECT storage_name FROM stored_file') as $name) {
            if (\is_string($name) && !\in_array($name, $this->worldFiles, true)) {
                $storage->delete($name);
            }
        }
        foreach ($this->created as $name) {
            $storage->delete($name);
        }
        parent::tearDown();
    }

    /** @var list<string> */
    private array $worldFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        /** @var list<string> $names */
        $names = $this->api->em()->getConnection()->fetchFirstColumn('SELECT storage_name FROM stored_file');
        $this->worldFiles = $names;
    }

    public function testUploadReencodesTheImageAndReturnsItsDescription(): void
    {
        $this->actor()->upload('/api/venues/'.$this->id('venueA').'/files', 'jpeg:120x80');
        self::assertStatus(201, $this->api);
        $file = $this->api->json();
        self::assertSame(['image/jpeg', 120, 80], [$file['mimeType'], $file['width'], $file['height']]);
        self::assertGreaterThan(0, $file['size']);

        $row = $this->api->em()->getConnection()->fetchAssociative('SELECT * FROM stored_file WHERE id = :id', ['id' => $file['id']]);
        self::assertIsArray($row);
        self::assertSame($this->id('venueA'), $row['venue_id']);
        self::assertNull($row['event_id']);
        self::assertSame(StoredFilePurpose::MapBackground->value, $row['purpose']);
        self::assertSame($this->user(Actor::GL)->getId()->toRfc4122(), $row['uploaded_by_id']);
        // Nom de stockage aléatoire, sans rapport avec le nom envoyé.
        self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/', self::s($row['storage_name']));

        $this->api->download('/api/files/'.self::s($file['id']));
        self::assertStatus(200, $this->api);
        self::assertSame($file['size'], \strlen($this->api->content()));
    }

    public function testUploadStripsMetadata(): void
    {
        $jpeg = UploadFixtures::image('jpeg', '32x32');
        $comment = 'position-secrete-48.8566';
        $bytes = substr($jpeg, 0, 2)."\xFF\xFE".pack('n', \strlen($comment) + 2).$comment.substr($jpeg, 2);

        $this->actor()->upload('/api/venues/'.$this->id('venueA').'/files', UploadFixtures::fromBytes($bytes, 'photo.jpg'));
        self::assertStatus(201, $this->api);
        $this->api->download('/api/files/'.$this->api->string('id'));
        self::assertStringNotContainsString($comment, $this->api->content());
    }

    public function testTypeIsDecidedByContentNotByNameOrDeclaredType(): void
    {
        $uri = '/api/venues/'.$this->id('venueA').'/files';

        // Du HTML nommé « .png » : refusé.
        $this->actor()->upload($uri, UploadFixtures::fromBytes('<html><script>alert(1)</script></html>', 'image.png'));
        self::assertViolation($this->api, 'file', 'file.unsupported_type');
        // Un SVG : refusé (pas de format vectoriel).
        $this->api->upload($uri, UploadFixtures::fromBytes('<svg xmlns="http://www.w3.org/2000/svg"/>', 'plan.svg'));
        self::assertViolation($this->api, 'file', 'file.unsupported_type');
        // Un PNG nommé « .txt » : accepté, servi comme PNG.
        $this->api->upload($uri, UploadFixtures::fromBytes(UploadFixtures::image('png', '10x10'), 'notes.txt'));
        self::assertStatus(201, $this->api);
        self::assertSame('image/png', $this->api->json()['mimeType']);
    }

    public function testUploadWithoutFileOrWithTooLargeDimensionsIsRefused(): void
    {
        $uri = '/api/venues/'.$this->id('venueA').'/files';
        $before = $this->api->dbInt('SELECT COUNT(*) FROM stored_file');

        $this->actor()->upload($uri, 'png:16x16', 'autre-champ');
        self::assertViolation($this->api, 'file', 'file.missing');
        $this->api->upload($uri, 'png:6001x8');
        self::assertViolation($this->api, 'file', 'file.dimensions_too_large');

        self::assertSame($before, $this->api->dbInt('SELECT COUNT(*) FROM stored_file'));
    }

    public function testQuotaPerVenue(): void
    {
        // Le lieu approche de son quota de 200 Mo.
        $this->api->em()->getConnection()->executeStatement('UPDATE stored_file SET size = :size WHERE id = :id', ['size' => 200 * 1024 * 1024 - 10, 'id' => $this->id('venueFileSpareA')]);

        $this->actor()->upload('/api/venues/'.$this->id('venueA').'/files', 'png:64x64');
        self::assertConflict($this->api, 'quota_exceeded');
        self::assertSame(200 * 1024 * 1024, $this->api->json()['quotaBytes']);

        // Le quota est propre à chaque lieu.
        $this->api->upload('/api/venues/'.$this->id('venueSpareA').'/files', 'png:64x64');
        self::assertStatus(201, $this->api);
    }

    public function testPublicFileHeaders(): void
    {
        // Fond du plan A, publié et affiché par l'évènement A publié : public, même sans session.
        $response = $this->api->anonymous()->download('/api/files/'.$this->id('mapImageA'));
        self::assertStatus(200, $this->api);
        self::assertSame('image/png', $response->headers->get('Content-Type'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertSame("default-src 'none'; sandbox", $response->headers->get('Content-Security-Policy'));
        self::assertStringStartsWith('inline', (string) $response->headers->get('Content-Disposition'));
        self::assertStringContainsString('public', (string) $response->headers->get('Cache-Control'));
        self::assertStringNotContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        // Le hors-ligne de l'image d'un plan publié en dépend : pas d'interdiction de cache hors ligne.
        self::assertFalse($response->headers->has('X-Offline-Cache'));
        self::assertSame(UploadFixtures::image('png', '16x16'), $this->api->content());
    }

    public function testPrivateFileIsNeverCachedAndNeverServedToStrangers(): void
    {
        // Fond d'un plan brouillon.
        $uri = '/api/files/'.$this->id('mapDraftImageA');

        $response = $this->actor()->download($uri);
        self::assertStatus(200, $this->api);
        self::assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertSame('deny', $response->headers->get('X-Offline-Cache'));

        $this->api->anonymous()->download($uri);
        self::assertStatus(401, $this->api);
        foreach ([Actor::ORGANIZER, Actor::GE, Actor::GL_OTHER, Actor::USER] as $actor) {
            $this->actor($actor)->download($uri);
            self::assertStatus(404, $this->api, $actor);
        }
    }

    public function testImageNotYetUsedByAMapIsReadableByVenueManagersOnly(): void
    {
        $uri = '/api/files/'.$this->id('venueFileSpareA');
        $this->actor()->download($uri);
        self::assertStatus(200, $this->api);
        $this->actor(Actor::ORGANIZER)->download($uri);
        self::assertStatus(404, $this->api);
        $this->actor(Actor::GL_OTHER)->download($uri);
        self::assertStatus(404, $this->api);
    }

    public function testPublishedUnusedMapImageIsReadableByThoseWhoMayReadTheMapButIsNotPublic(): void
    {
        $uri = '/api/files/'.$this->id('mapPublishedUnusedImageA');
        $this->api->anonymous()->download($uri);
        self::assertStatus(401, $this->api);
        $response = $this->actor(Actor::ORGANIZER)->download($uri);
        self::assertStatus(200, $this->api);
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        // HL-05 : l'image d'un plan publié reste disponible hors ligne à qui a le droit de la lire.
        self::assertFalse($response->headers->has('X-Offline-Cache'));
        $this->actor(Actor::GE_OTHER_VENUE)->download($uri);
        self::assertStatus(404, $this->api);
    }

    public function testEventCoverIsPublicOnlyWhileTheEventIsPublished(): void
    {
        $event = $this->world->get('eventA');
        \assert($event instanceof Event);
        $cover = $this->stored(StoredFilePurpose::EventCover, event: $event);
        $event->cover = $cover;
        $this->api->em()->flush();
        $uri = '/api/files/'.$cover->id->toRfc4122();

        $response = $this->api->anonymous()->download($uri);
        self::assertStatus(200, $this->api);
        self::assertStringContainsString('public', (string) $response->headers->get('Cache-Control'));

        $this->api->em()->getConnection()->update('event', ['status' => EventStatus::Draft->value], ['id' => $event->id->toRfc4122()]);
        $this->api->em()->clear();

        $this->api->anonymous()->download($uri);
        self::assertStatus(401, $this->api);
        // Le gestionnaire du lieu n'a aucun droit sur les fichiers d'un évènement.
        $this->actor()->download($uri);
        self::assertStatus(404, $this->api);
    }

    public function testBadgeLogoIsNeverPublic(): void
    {
        $event = $this->world->get('eventA');
        \assert($event instanceof Event);
        $logo = $this->stored(StoredFilePurpose::BadgeLogo, event: $event);
        $uri = '/api/files/'.$logo->id->toRfc4122();

        $this->api->anonymous()->download($uri);
        self::assertStatus(401, $this->api);
        $this->actor(Actor::USER)->download($uri);
        self::assertStatus(404, $this->api);
        $this->actor()->download($uri);
        self::assertStatus(404, $this->api);
    }

    public function testInstanceLogoIsPublicOnceChosen(): void
    {
        $logo = $this->stored(StoredFilePurpose::InstanceLogo);
        $uri = '/api/files/'.$logo->id->toRfc4122();

        // Envoyé mais pas (encore) choisi comme logo : réservé à l'administration de l'instance.
        $this->api->anonymous()->download($uri);
        self::assertStatus(401, $this->api);
        $this->actor(Actor::USER)->download($uri);
        self::assertStatus(404, $this->api);

        static::getContainer()->get(InstanceSettingsStore::class)->synchronized(static function (InstanceSettings $settings) use ($logo): void {
            $settings->setLogoFileId($logo->id);
        });
        $this->api->em()->flush();

        $response = $this->api->anonymous()->download($uri);
        self::assertStatus(200, $this->api);
        self::assertStringContainsString('public', (string) $response->headers->get('Cache-Control'));
    }

    public function testUploadInstanceLogoReplacesThePreviousOne(): void
    {
        $this->actor(Actor::SA)->upload('/api/instance/logo', 'png:32x32');
        self::assertStatus(204, $this->api);
        $this->api->anonymous()->get('/api/instance');
        $first = $this->api->string('logo');
        $this->api->download($first);
        self::assertStatus(200, $this->api);
        self::assertCount(1, $this->audit('instance.logo_updated'));

        $this->actor(Actor::SA)->upload('/api/instance/logo', 'webp:48x48');
        self::assertStatus(204, $this->api);
        $this->api->anonymous()->get('/api/instance');
        $second = $this->api->string('logo');
        self::assertNotSame($first, $second);
        self::assertSame(1, $this->api->dbInt("SELECT COUNT(*) FROM stored_file WHERE purpose = 'instance_logo'"));
        $this->actor(Actor::SA)->download($first);
        self::assertStatus(404, $this->api);

        // Un fichier refusé laisse le logo en place.
        $this->api->upload('/api/instance/logo', 'text:<svg/>');
        self::assertViolation($this->api, 'file', 'file.unsupported_type');
        $this->api->anonymous()->get('/api/instance');
        self::assertSame($second, $this->api->string('logo'));
    }

    public function testDuplicationOverQuotaLeavesNoFileBehind(): void
    {
        // Trois plans de 100 Mo : le quota de la copie est dépassé au troisième.
        $this->api->em()->getConnection()->executeStatement('UPDATE stored_file SET size = :size WHERE id IN (SELECT image_id FROM venue_map WHERE venue_id = :venue)', ['size' => 100 * 1024 * 1024, 'venue' => $this->id('venueA')]);
        $this->api->em()->clear();
        $files = self::storedFileCount();
        $venues = $this->api->dbInt('SELECT COUNT(*) FROM venue');

        $this->actor(Actor::AD_GL)->post('/api/venues/'.$this->id('venueA').'/duplicate', ['name' => 'Copie trop lourde']);
        self::assertConflict($this->api, 'quota_exceeded');
        self::assertSame($files, self::storedFileCount());
        self::assertSame($venues, $this->api->dbInt('SELECT COUNT(*) FROM venue'));
    }

    public function testAMapOfAnotherVenueNeverMakesAFilePublic(): void
    {
        // Ligne incohérente (l'évènement publié B « afficherait » un plan du lieu A) : elle ne publie rien.
        $this->api->em()->getConnection()->update('event_map', ['map_id' => $this->id('mapPublishedUnusedA')], ['id' => $this->id('eventMapB')]);

        $this->api->anonymous()->download('/api/files/'.$this->id('mapPublishedUnusedImageA'));
        self::assertStatus(401, $this->api);
    }

    private static function storedFileCount(): int
    {
        return iterator_count(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::storageDirectory(), \FilesystemIterator::SKIP_DOTS)));
    }

    public function testUnknownFileIsNotFound(): void
    {
        $this->actor()->download('/api/files/01900000-0000-7000-8000-000000000000');
        self::assertStatus(404, $this->api);
        $this->api->download('/api/files/pas-un-identifiant');
        self::assertStatus(404, $this->api);
    }

    private function stored(StoredFilePurpose $purpose, ?Event $event = null): StoredFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'file-test-');
        file_put_contents($path, UploadFixtures::image('png', '24x24'));
        try {
            $file = static::getContainer()->get(StoredFiles::class)->storeFromPath($path, $purpose, event: $event);
        } finally {
            @unlink($path);
        }
        $this->api->em()->flush();
        $this->created[] = $file->storageName;

        return $file;
    }
}

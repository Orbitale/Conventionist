<?php

declare(strict_types=1);

namespace App\Tests\Event;

use App\Domain\Event\Maintenance\EventMaintenance;
use App\Domain\File\FileStorage;
use App\Domain\File\UnusedFilesPurge;
use App\Tests\Security\Tooling\RateLimits;
use App\Tests\Security\Tooling\Services;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Mime\Email;

/**
 * Images d'un évènement (EVT-04, BADGE-04, SEC-10) et anonymisation automatique (EVT-13).
 */
final class EventFileTest extends EventApiTestCase
{
    public function testACoverIsUploadedUsedThenReplaced(): void
    {
        $uri = '/api/events/'.$this->id('eventA').'/files';
        $this->actor()->upload($uri.'?purpose=event_cover', 'png:64x32');
        self::assertStatus(201, $this->api);
        $file = $this->api->json();
        self::assertSame(['image/png', 64, 32], [$file['mimeType'], $file['width'], $file['height']]);

        $this->actor()->put('/api/events/'.$this->id('eventA'), ['name' => 'Festival A', 'slug' => 'festival-a', 'coverId' => $file['id'], 'version' => 1]);
        self::assertStatus(200, $this->api);
        self::assertSame($file['id'], $this->api->json()['coverId']);
        // L'ancienne couverture n'est plus référencée : elle est supprimée.
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM stored_file WHERE id = :id', ['id' => $this->id('eventCoverA')]));

        // Celle d'un autre évènement du même gérant n'est pas acceptée.
        $this->actor()->put('/api/events/'.$this->id('eventUnscheduledA'), ['name' => 'Off', 'slug' => 'festival-a-off', 'coverId' => $file['id'], 'version' => 1]);
        self::assertViolation($this->api, 'coverId', 'file.unknown');
    }

    public function testPurposeIsLimitedToEventImages(): void
    {
        $uri = '/api/events/'.$this->id('eventA').'/files';
        $this->actor()->upload($uri.'?purpose=badge_logo', 'png:16x16');
        self::assertStatus(201, $this->api);
        $this->actor()->upload($uri.'?purpose=map_background', 'png:16x16');
        self::assertStatus(422, $this->api);
        $this->actor()->upload($uri, 'png:16x16');
        self::assertStatus(422, $this->api);
        $this->actor()->upload('/api/events/'.$this->id('eventArchivedA').'/files?purpose=event_cover', 'png:16x16');
        self::assertStatus(404, $this->api);
    }

    public function testUploadsAreRateLimitedPerAccount(): void
    {
        $uri = '/api/events/'.$this->id('eventA').'/files?purpose=event_cover';
        $this->actor();
        RateLimits::enableWith(static::getContainer(), ['file_upload_account'], ['file_upload_account' => 2]);
        foreach ([201, 201, 429] as $status) {
            $this->api->upload($uri, 'png:16x16');
            self::assertStatus($status, $this->api);
        }
        self::assertNotEmpty($this->api->client->getResponse()->headers->get('Retry-After'));

        static::mockTime('+2 hours');
        $this->actor()->upload($uri, 'png:16x16');
        self::assertStatus(201, $this->api);
        self::assertSame(60, RateLimits::limit('file_upload_account'));
    }

    public function testAnImageNeverUsedIsDeletedAfterADay(): void
    {
        $purge = Services::get(static::getContainer(), UnusedFilesPurge::class);
        $files = Services::get(static::getContainer(), FileStorage::class);
        $this->actor()->upload('/api/events/'.$this->id('eventA').'/files?purpose=event_cover', 'png:16x16');
        $id = self::str($this->api->json()['id']);
        $name = $this->api->dbString('SELECT storage_name FROM stored_file WHERE id = :id', ['id' => $id]);
        $purge();
        self::assertFileExists($files->path($name));

        static::mockTime('+25 hours');
        self::assertGreaterThanOrEqual(1, $purge());
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM stored_file WHERE id = :id', ['id' => $id]));
        self::assertFileDoesNotExist($files->path($name));
        // Une image utilisée reste, quel que soit son âge.
        self::assertSame(1, $this->api->dbInt('SELECT COUNT(*) FROM stored_file WHERE id = :id', ['id' => $this->id('eventCoverA')]));
        self::assertSame(0, $purge());
    }

    public function testPersonalDataIsAnonymizedTwentyFourMonthsAfterTheEnd(): void
    {
        $maintenance = Services::get(static::getContainer(), EventMaintenance::class);
        $name = fn (): string => $this->api->dbString('SELECT name FROM registration WHERE id = :id', ['id' => $this->id('registrationPastA')]);
        $notices = fn (): int => \count(array_filter($this->emails(), static fn (Email $m): bool => str_starts_with((string) $m->getSubject(), 'Anonymisation prochaine')));
        self::assertSame(['notices' => 0, 'anonymized' => 0], $maintenance());

        // L'évènement a fini le 2027-03-12 : annonce à partir du 2029-02-10, anonymisation 30 jours après.
        static::mockTime(new \DateTimeImmutable('2029-02-20 10:00', new \DateTimeZone('UTC')));
        self::assertSame(['notices' => 1, 'anonymized' => 0], $maintenance());
        self::assertSame(1, $notices());
        self::assertSame(['notices' => 0, 'anonymized' => 0], $maintenance(), 'Annoncé une seule fois.');

        // 24 mois sont passés, mais pas 30 jours depuis l'annonce.
        static::mockTime(new \DateTimeImmutable('2029-03-15 10:00', new \DateTimeZone('UTC')));
        self::assertSame(['notices' => 0, 'anonymized' => 0], $maintenance());
        self::assertSame('Visiteuse de l\'édition passée', $name());

        static::mockTime(new \DateTimeImmutable('2029-03-23 10:00', new \DateTimeZone('UTC')));
        self::assertSame(1, $maintenance()['anonymized']);
        self::assertSame('Anonyme', $name());
        self::assertSame(['event.event.anonymized'], $this->auditActions('eventPastA'));
        self::assertSame(0, $maintenance()['anonymized']);
        self::assertSame('2029-03-23', Clock::get()->now()->format('Y-m-d'));
    }
}

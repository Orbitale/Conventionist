<?php

declare(strict_types=1);

namespace App\DataFixtures;

use App\Domain\File\FileStorage;
use App\Entity\Enum\EventStatus;
use App\Entity\Enum\StoredFilePurpose;
use App\Entity\Event;
use App\Entity\EventManager;
use App\Entity\EventMap;
use App\Entity\StoredFile;
use App\Entity\User;
use App\Entity\Venue;
use App\Entity\VenueMap;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;

/**
 * Évènements des données d'exemple (DEMO-01), à la « Maison des associations », gérés par GE et AD :
 *
 *  - `EventFixtures::MAIN` : à venir (dans 30 jours, trois jours), publié, programme publié, tout
 *    est ouvert ; son programme est dans `ScheduleFixtures` ;
 *  - `EventFixtures::DRAFT` : en brouillon, dans 120 jours, sans programme ;
 *  - `EventFixtures::ARCHIVED` : l'édition précédente, archivée.
 *
 * L'évènement **en cours** le jour où on regarde est dans `LiveEventFixtures`.
 */
final class EventFixtures extends Fixture implements DependentFixtureInterface
{
    public const string MAIN = 'event-main';
    public const string DRAFT = 'event-draft';
    public const string ARCHIVED = 'event-archived';
    public const string TIMEZONE = 'Europe/Paris';

    public function __construct(private readonly ReferenceDate $referenceDate, private readonly FileStorage $storage)
    {
    }

    public function getDependencies(): array
    {
        return [AccountFixtures::class, VenueFixtures::class];
    }

    public function load(ObjectManager $manager): void
    {
        $main = $this->event($manager, self::MAIN, 'Festival des mondes imaginaires', 'festival-des-mondes-imaginaires', '+30 days 10:00', '+32 days 18:00', '-60 days 09:00', EventStatus::Published);
        $main->schedulePublished = true;
        $main->description = '<p>Trois jours de <strong>jeux</strong>, de concerts et de rencontres, ouverts à toutes et tous.</p><ul><li>Entrée libre</li><li>Restauration sur place</li></ul>';
        $main->ticketingUrl = 'https://billetterie.example.org/festival-des-mondes-imaginaires';
        $main->contactEmail = 'contact@festival-des-mondes.invalid';
        $main->proposalsOpen = true;
        $main->proposalsDeadline = $this->referenceDate->at('+20 days 23:59', self::TIMEZONE);
        $main->registrationsOpen = true;
        $main->registrationsOpenAt = $this->referenceDate->at('-10 days 09:00', self::TIMEZONE);
        $main->volunteerApplicationsOpen = true;
        $main->volunteerApplicationsDeadline = $this->referenceDate->at('+25 days 23:59', self::TIMEZONE);
        $main->maxConcurrentSeats = 4;
        $main->cover = $this->cover($manager, $main);
        $manager->persist(new EventMap($main, $this->getReference(VenueFixtures::MAP_GROUND, VenueMap::class)));

        $draft = $this->event($manager, self::DRAFT, 'Nuit du conte', 'nuit-du-conte', '+120 days 18:00', '+121 days 02:00', '-3 days 15:00', EventStatus::Draft);
        $draft->description = '<p>Une soirée de contes, en préparation.</p>';

        $archived = $this->event($manager, self::ARCHIVED, 'Festival des mondes imaginaires — édition précédente', 'festival-des-mondes-imaginaires-precedent', '-335 days 10:00', '-334 days 18:00', '-420 days 09:00', EventStatus::Archived);
        $archived->schedulePublished = true;
        $archived->description = '<p>L\'édition précédente, archivée.</p>';

        $manager->flush();
    }

    private function event(ObjectManager $manager, string $reference, string $name, string $slug, string $from, string $to, string $createdAt, EventStatus $status): Event
    {
        $created = $this->referenceDate->at($createdAt, self::TIMEZONE);
        $event = new Event(
            $this->getReference(VenueFixtures::VENUE, Venue::class),
            $name,
            $slug,
            $this->referenceDate->at($from, self::TIMEZONE),
            $this->referenceDate->at($to, self::TIMEZONE),
            self::TIMEZONE,
            $created,
        );
        $event->status = $status;
        $manager->persist($event);
        foreach (['AD', 'GE'] as $index => $role) {
            $manager->persist(new EventManager($event, $this->getReference(AccountFixtures::ref($role), User::class), $created->modify(\sprintf('+%d hours', $index))));
        }
        $this->addReference($reference, $event);

        return $event;
    }

    /**
     * Couverture dessinée.
     */
    private function cover(ObjectManager $manager, Event $event): StoredFile
    {
        [$width, $height] = [1200, 480];
        $image = imagecreatetruecolor($width, $height);
        for ($y = 0; $y < $height; ++$y) {
            $ratio = $y / $height;
            imageline($image, 0, $y, $width, $y, (int) imagecolorallocate($image, (int) (38 + 60 * $ratio), (int) (32 + 40 * $ratio), (int) (84 + 70 * $ratio)));
        }
        $star = (int) imagecolorallocate($image, 250, 236, 190);
        for ($i = 0; $i < 60; ++$i) {
            imagefilledellipse($image, ($i * 197) % $width, ($i * 83) % (int) ($height * 0.7), 3 + $i % 4, 3 + $i % 4, $star);
        }
        imagefilledellipse($image, 960, 130, 130, 130, $star);
        [$storageName, $size] = FixtureImage::store($this->storage, 'fixtures-event-cover-main', $image);

        $file = new StoredFile($storageName, StoredFilePurpose::EventCover, 'image/png', $width, $height, $size, $event->createdAt);
        $file->event = $event;
        $manager->persist($file);

        return $file;
    }
}

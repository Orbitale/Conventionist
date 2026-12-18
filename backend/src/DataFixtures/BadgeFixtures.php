<?php

declare(strict_types=1);

namespace App\DataFixtures;

use App\Entity\BadgeEntry;
use App\Entity\BadgeType;
use App\Entity\Enum\BadgeEntrySource;
use App\Entity\Enum\BadgeFormat;
use App\Entity\Event;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;

/**
 * Badges des données d'exemple (DEMO-01) : deux listes libres de l'évènement principal. Les types
 * « Bénévoles » et « Animateurs » naissent avec l'évènement et se remplissent au premier recalcul,
 * à l'ouverture de leur liste.
 */
final class BadgeFixtures extends Fixture implements DependentFixtureInterface
{
    public function __construct(private readonly ReferenceDate $referenceDate)
    {
    }

    public function getDependencies(): array
    {
        return [EventFixtures::class];
    }

    public function load(ObjectManager $manager): void
    {
        $event = $this->getReference(EventFixtures::MAIN, Event::class);
        $createdAt = $this->referenceDate->at('-5 days 14:00', EventFixtures::TIMEZONE);

        // Un doublon (« Camille Durand »), un nom accentué et un nom très long : de quoi essayer le
        // dédoublonnage et l'ajustement du texte.
        $staff = new BadgeType($event, 'Équipe d\'organisation', 'STAFF', '#f1c21b');
        $staff->position = 2;
        $this->fill($manager, $staff, $createdAt, [
            ['Camille Durand', 'Direction'],
            ['Camille Durand', null],
            ['Zoé Ÿann-Noëlle Œuvrard', 'Régie générale'],
            ['Marie-Antoinette Élisabeth de La Rochefoucauld-Montmorency', 'Accueil des artistes'],
        ]);

        $press = new BadgeType($event, 'Presse', 'PRESSE', '#198038');
        $press->position = 3;
        $press->format = BadgeFormat::A6;
        $this->fill($manager, $press, $createdAt, [
            ['Sacha Lefèvre', 'La Gazette des volcans'],
            ['Dominique Petit', 'Radio des dômes'],
        ]);

        $manager->flush();
    }

    /**
     * @param list<array{string, string|null}> $people
     */
    private function fill(ObjectManager $manager, BadgeType $type, \DateTimeImmutable $createdAt, array $people): void
    {
        $manager->persist($type);
        foreach ($people as [$name, $secondaryLine]) {
            $entry = new BadgeEntry($type, BadgeEntrySource::Manual, $name, $createdAt);
            $entry->secondaryLine = $secondaryLine;
            $manager->persist($entry);
        }
    }
}

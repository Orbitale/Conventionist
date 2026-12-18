<?php

declare(strict_types=1);

namespace App\DataFixtures;

use App\Domain\File\FileStorage;
use App\Entity\Enum\LocationType;
use App\Entity\Enum\MapShape;
use App\Entity\Enum\StoredFilePurpose;
use App\Entity\Location;
use App\Entity\LocationEquipment;
use App\Entity\MapElement;
use App\Entity\StoredFile;
use App\Entity\User;
use App\Entity\Venue;
use App\Entity\VenueAuthorizedOrganizer;
use App\Entity\VenueManager;
use App\Entity\VenueMap;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;

/**
 * Lieu des données d'exemple (DEMO-02) : « Maison des associations », deux étages, des salles et
 * des stands, deux plans dont un publié et numéroté. Géré par GL et AD (AD peut donc le dupliquer),
 * GE y est organisateur autorisé.
 *
 * Références pour les fixtures des autres domaines :
 *  - `VenueFixtures::VENUE` (`Venue`), `VenueFixtures::MAP_GROUND` (`VenueMap`, publié) ;
 *  - `VenueFixtures::location('<code>')` (`Location`) : `ground`, `first`, `hall`, `ada`, `grace`,
 *    `hedy`, `workshop`, `booth-1` … `booth-4`, `storage` (désactivé).
 */
final class VenueFixtures extends Fixture implements DependentFixtureInterface
{
    public const string VENUE = 'venue-main';
    public const string MAP_GROUND = 'venue-map-ground';

    private const int IMAGE_WIDTH = 1200;
    private const int IMAGE_HEIGHT = 800;

    /**
     * Rez-de-chaussée : rectangles relatifs [x1, y1, x2, y2] dessinés sur l'image et repris comme
     * polygones du plan.
     */
    private const array GROUND_SHAPES = [
        'hall' => [0.05, 0.08, 0.55, 0.55],
        'ada' => [0.60, 0.08, 0.95, 0.40],
        'grace' => [0.60, 0.45, 0.95, 0.90],
        'booth-1' => [0.08, 0.14, 0.20, 0.26],
        'booth-2' => [0.24, 0.14, 0.36, 0.26],
        'booth-3' => [0.08, 0.36, 0.20, 0.48],
        'booth-4' => [0.24, 0.36, 0.36, 0.48],
    ];

    /** Numéros du plan, dans l'ordre « raisonnablement accessible » (PLAN-07). */
    private const array GROUND_NUMBERS = ['ada' => 1, 'hall' => 2, 'booth-1' => 3, 'booth-2' => 4, 'booth-3' => 5, 'booth-4' => 6, 'grace' => 7];

    public function __construct(private readonly ReferenceDate $referenceDate, private readonly FileStorage $storage)
    {
    }

    public static function location(string $code): string
    {
        return 'venue-location-'.$code;
    }

    public function getDependencies(): array
    {
        return [AccountFixtures::class];
    }

    public function load(ObjectManager $manager): void
    {
        $createdAt = $this->referenceDate->at('-80 days 09:00');

        $venue = new Venue('Maison des associations', '12 rue de la Paix', $createdAt);
        $venue->city = 'Clermont-Ferrand';
        $venue->contactDetails = "Accueil : 04 73 00 00 00\naccueil@maison-des-associations.invalid";
        $venue->accessInfo = 'Tram A, arrêt « Maison des associations ». Parking vélos dans la cour.';
        $venue->accessibilityInfo = 'Entrée de plain-pied côté cour, ascenseur vers l\'étage, sanitaires adaptés au rez-de-chaussée.';
        $manager->persist($venue);
        $this->addReference(self::VENUE, $venue);

        $manager->persist(new VenueManager($venue, $this->getReference(AccountFixtures::ref('GL'), User::class), $createdAt));
        $manager->persist(new VenueManager($venue, $this->getReference(AccountFixtures::ref('AD'), User::class), $createdAt->modify('+1 day')));
        $manager->persist(new VenueAuthorizedOrganizer($venue, $this->getReference(AccountFixtures::ref('GE'), User::class), $createdAt->modify('+2 days')));

        // Agencement.
        $ground = $this->place($manager, $venue, 'ground', LocationType::Floor, 'Rez-de-chaussée', null, 0);
        $first = $this->place($manager, $venue, 'first', LocationType::Floor, 'Étage', null, 1);

        $hall = $this->place($manager, $venue, 'hall', LocationType::Room, 'Grande salle', $ground, 0, 200, 'Portes à double battant, boucle magnétique.', ['Chaises' => 200, 'Sonorisation' => 1]);
        $this->place($manager, $venue, 'ada', LocationType::Room, 'Salle Ada', $ground, 1, 30, 'De plain-pied.', ['Tables' => 6, 'Chaises' => 30, 'Vidéoprojecteur' => 1]);
        $this->place($manager, $venue, 'grace', LocationType::Room, 'Salle Grace', $ground, 2, 40, null, ['Tables' => 8, 'Chaises' => 40]);
        $storage = $this->place($manager, $venue, 'storage', LocationType::Room, 'Réserve', $ground, 3);
        $storage->active = false;
        for ($i = 1; $i <= 4; ++$i) {
            $this->place($manager, $venue, 'booth-'.$i, LocationType::Booth, 'Stand '.$i, $hall, $i - 1, 4, null, ['Table' => 1, 'Chaises' => 2]);
        }
        $this->place($manager, $venue, 'hedy', LocationType::Room, 'Salle Hedy', $first, 0, 20, 'Accessible par l\'ascenseur.', ['Tables' => 4, 'Chaises' => 20]);
        $this->place($manager, $venue, 'workshop', LocationType::Room, 'Atelier', $first, 1, 12, 'Accessible par l\'ascenseur.', ['Établis' => 3]);

        // Plans : le rez-de-chaussée, publié et numéroté ; l'étage, encore en brouillon.
        $groundMap = new VenueMap($venue, 'Rez-de-chaussée', $this->image($manager, $venue, 'ground', self::GROUND_SHAPES, $createdAt));
        $groundMap->subject = $ground;
        $groundMap->published = true;
        $manager->persist($groundMap);
        $this->addReference(self::MAP_GROUND, $groundMap);
        foreach (self::GROUND_SHAPES as $code => [$x1, $y1, $x2, $y2]) {
            $element = new MapElement($groundMap, $this->getReference(self::location($code), Location::class), MapShape::Polygon, [
                ['x' => $x1, 'y' => $y1], ['x' => $x2, 'y' => $y1], ['x' => $x2, 'y' => $y2], ['x' => $x1, 'y' => $y2],
            ]);
            $element->number = self::GROUND_NUMBERS[$code];
            $manager->persist($element);
        }

        $firstShapes = ['hedy' => [0.10, 0.15, 0.50, 0.70], 'workshop' => [0.58, 0.15, 0.92, 0.70]];
        $firstMap = new VenueMap($venue, 'Étage (brouillon)', $this->image($manager, $venue, 'first', $firstShapes, $createdAt));
        $firstMap->subject = $first;
        $firstMap->position = 1;
        $manager->persist($firstMap);
        $marker = new MapElement($firstMap, $this->getReference(self::location('hedy'), Location::class), MapShape::Marker, [['x' => 0.30, 'y' => 0.42]]);
        $marker->number = 1;
        $manager->persist($marker);

        $manager->flush();
    }

    /**
     * @param array<string, int> $equipment quantité par nom
     */
    private function place(ObjectManager $manager, Venue $venue, string $code, LocationType $type, string $name, ?Location $parent, int $position, ?int $capacity = null, ?string $accessibilityNotes = null, array $equipment = []): Location
    {
        $location = new Location($venue, $type, $name);
        $location->parent = $parent;
        $location->position = $position;
        $location->capacity = $capacity;
        $location->accessibilityNotes = $accessibilityNotes;
        $manager->persist($location);
        foreach ($equipment as $label => $quantity) {
            $item = new LocationEquipment($location, $label);
            $item->quantity = $quantity;
            $manager->persist($item);
        }
        $this->addReference(self::location($code), $location);

        return $location;
    }

    /**
     * Image de fond dessinée (murs des salles).
     *
     * @param array<string, array{float, float, float, float}> $shapes
     */
    private function image(ObjectManager $manager, Venue $venue, string $code, array $shapes, \DateTimeImmutable $createdAt): StoredFile
    {
        [$storageName, $size] = FixtureImage::store($this->storage, 'fixtures-venue-map-'.$code, FixtureImage::floorPlan($shapes, self::IMAGE_WIDTH, self::IMAGE_HEIGHT));

        $file = new StoredFile($storageName, StoredFilePurpose::MapBackground, 'image/png', self::IMAGE_WIDTH, self::IMAGE_HEIGHT, $size, $createdAt);
        $file->venue = $venue;
        $manager->persist($file);

        return $file;
    }
}

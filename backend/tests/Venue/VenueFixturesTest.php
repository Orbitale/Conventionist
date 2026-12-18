<?php

declare(strict_types=1);

namespace App\Tests\Venue;

use App\DataFixtures\AccountFixtures;
use App\DataFixtures\DemoAccounts;
use App\DataFixtures\VenueFixtures;
use App\Domain\File\FileStorage;
use App\Entity\User;
use App\Tests\Security\Tooling\ApiTestCase;
use Doctrine\Common\DataFixtures\Executor\ORMExecutor;
use Doctrine\Common\DataFixtures\Loader;

/**
 * DEMO-02 : les données d'exemple du lieu se chargent et donnent un lieu utilisable de bout en bout.
 */
final class VenueFixturesTest extends ApiTestCase
{
    private static function str(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    public function testFixturesGiveAUsableVenue(): void
    {
        $container = static::getContainer();
        $loader = new Loader();
        $loader->addFixture($container->get(AccountFixtures::class));
        $loader->addFixture($container->get(VenueFixtures::class));
        new ORMExecutor($this->api->em())->execute($loader->getFixtures(), true);
        $this->api->em()->clear();

        $manager = $this->api->em()->getRepository(User::class)->findOneBy(['email' => DemoAccounts::ACCOUNTS['GL'][0]]);
        self::assertInstanceOf(User::class, $manager);

        $this->api->as($manager)->get('/api/venues');
        self::assertStatus(200, $this->api);
        $venues = $this->api->members();
        self::assertSame(['Maison des associations'], array_column($venues, 'name'));
        self::assertSame(12, $venues[0]['locationCount']);
        $venueId = self::str($venues[0]['id']);

        $this->api->get('/api/venues/'.$venueId.'/maps');
        $maps = $this->api->members();
        self::assertSame(['Rez-de-chaussée', 'Étage (brouillon)'], array_column($maps, 'name'));
        self::assertSame([true, false], array_column($maps, 'published'));
        self::assertSame([7, 1], array_column($maps, 'elementCount'));

        // Le plan publié est déjà numéroté dans l'ordre de PLAN-07 : renuméroter ne change rien.
        $this->api->post('/api/maps/'.self::str($maps[0]['id']).'/renumber?dryRun=true', ['version' => $maps[0]['version']]);
        self::assertStatus(200, $this->api);
        self::assertSame([], $this->api->members('changes'));

        // L'image de fond existe et se lit.
        $this->api->download('/api/files/'.self::str($maps[0]['imageId']));
        self::assertStatus(200, $this->api);
        $info = getimagesizefromstring($this->api->content());
        self::assertIsArray($info);
        self::assertSame([1200, 800], [$info[0], $info[1]]);

        // L'organisatrice autorisée voit le lieu parmi ceux où créer un évènement.
        $organizer = $this->api->em()->getRepository(User::class)->findOneBy(['email' => DemoAccounts::ACCOUNTS['GE'][0]]);
        self::assertInstanceOf(User::class, $organizer);
        $this->api->as($organizer)->get('/api/organizable-venues');
        self::assertSame(['Maison des associations'], array_column($this->api->members(), 'name'));

        self::assertFileExists($container->get(FileStorage::class)->path(sha1('fixtures-venue-map-ground')));
    }
}

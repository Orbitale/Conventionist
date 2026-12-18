<?php

declare(strict_types=1);

namespace App\Tests\Event;

use App\Entity\User;
use App\Tests\Event\World\EventWorldContributor;
use App\Tests\Security\Matrix\Actor;
use App\Tests\Security\Tooling\ApiTestCase;
use App\Tests\Security\Tooling\ApiTester;
use App\Tests\Security\World\MatrixWorld;

/**
 * Tests d'API des évènements et du programme : ils partent du monde de référence de la matrice
 * (`World/EventWorldContributor.php`) et s'adressent aux objets par leur nom.
 */
abstract class EventApiTestCase extends ApiTestCase
{
    protected MatrixWorld $world;

    protected function setUp(): void
    {
        parent::setUp();
        // Le monde s'arrête aux évènements et au programme : les inscriptions et le bénévolat qu'ajoutent
        // les domaines suivants changeraient les compteurs vérifiés ici (la matrice, elle, voit tout).
        $this->world = new MatrixWorld($this->api, static::getContainer());
        $last = (new EventWorldContributor())->order();
        foreach (MatrixWorld::contributors() as $contributor) {
            if ($contributor->order() <= $last) {
                $contributor->build($this->world);
            }
        }
        $this->world->em()->flush();
    }

    protected function id(string $name): string
    {
        return (string) $this->world->scalar($name);
    }

    protected function actor(string $actor = Actor::GE): ApiTester
    {
        return $this->api->as($this->world->user($actor));
    }

    protected function user(string $actor): User
    {
        return $this->world->user($actor);
    }

    /**
     * Objet nommé du monde de référence, de la classe attendue.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    protected function object(string $name, string $class): object
    {
        $object = $this->world->get($name);
        self::assertInstanceOf($class, $object);

        return $object;
    }

    protected static function str(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    /**
     * Liste d'objets d'une réponse JSON.
     *
     * @return list<array<string, mixed>>
     */
    protected static function rows(mixed $value): array
    {
        self::assertIsArray($value);
        self::assertTrue(array_is_list($value));
        self::assertContainsOnlyArray($value);
        /** @var list<array<string, mixed>> $rows */
        $rows = $value;

        return $rows;
    }

    /**
     * Instant relatif au début de l'évènement A (12 h, heure de Paris), au format de l'API.
     */
    protected function at(string $offset): string
    {
        $start = new \DateTimeImmutable((string) $this->world->scalar('eventAStartsAt'));

        return $start->modify($offset)->format(\DATE_ATOM);
    }

    protected static function assertViolation(ApiTester $api, string $property, string $code): void
    {
        self::assertStatus(422, $api);
        $violations = $api->json()['violations'] ?? [];
        self::assertIsArray($violations);
        $found = array_filter($violations, static fn (mixed $v): bool => \is_array($v) && $property === $v['propertyPath'] && $code === $v['message']);
        self::assertNotEmpty($found, json_encode($violations, \JSON_THROW_ON_ERROR));
    }

    protected static function assertConflict(ApiTester $api, string $code): void
    {
        self::assertStatus(409, $api);
        self::assertSame($code, $api->code());
    }

    /**
     * Actions du journal rattachées à un évènement, de la plus ancienne à la plus récente.
     *
     * @return list<string>
     */
    protected function auditActions(string $eventName): array
    {
        /** @var list<string> $actions */
        $actions = $this->api->em()->getConnection()->fetchFirstColumn('SELECT action FROM audit_log WHERE scope_id = :id ORDER BY id', ['id' => $this->id($eventName)]);

        return $actions;
    }
}

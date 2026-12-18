<?php

declare(strict_types=1);

namespace App\Tests\Badge;

use App\Entity\User;
use App\Tests\Badge\World\BadgeWorldContributor;
use App\Tests\Event\World\EventWorldContributor;
use App\Tests\Security\Matrix\Actor;
use App\Tests\Security\Tooling\ApiTestCase;
use App\Tests\Security\Tooling\ApiTester;
use App\Tests\Security\World\MatrixWorld;

/**
 * Tests d'API des badges : monde de référence jusqu'aux évènements, plus celui des badges. Les
 * mondes des autres domaines n'y entrent pas : ils ajoutent des bénévoles et des séances.
 */
abstract class BadgeApiTestCase extends ApiTestCase
{
    protected MatrixWorld $world;

    protected function setUp(): void
    {
        parent::setUp();
        $this->world = new MatrixWorld($this->api, static::getContainer());
        $events = new EventWorldContributor()->order();
        foreach (MatrixWorld::contributors() as $contributor) {
            if ($contributor->order() <= $events || $contributor instanceof BadgeWorldContributor) {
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
     * @return list<array<string, mixed>>
     */
    protected static function rows(mixed $value): array
    {
        self::assertIsArray($value);
        $rows = [];
        foreach ($value as $item) {
            self::assertIsArray($item);
            $row = [];
            foreach ($item as $key => $field) {
                $row[(string) $key] = $field;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    protected static function assertViolation(ApiTester $api, string $property, string $code): void
    {
        self::assertStatus(422, $api);
        $found = array_filter(self::rows($api->json()['violations'] ?? null), static fn (array $v): bool => $property === $v['propertyPath'] && $code === $v['message']);
        self::assertNotEmpty($found, $api->content());
    }

    protected static function assertConflict(ApiTester $api, string $code): void
    {
        self::assertStatus(409, $api);
        self::assertSame($code, $api->code());
    }

    /**
     * @return list<string>
     */
    protected function auditActions(string $eventName): array
    {
        /** @var list<string> $actions */
        $actions = $this->api->em()->getConnection()->fetchFirstColumn('SELECT action FROM audit_log WHERE scope_id = :id ORDER BY id', ['id' => $this->id($eventName)]);

        return $actions;
    }
}

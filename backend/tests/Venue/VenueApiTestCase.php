<?php

declare(strict_types=1);

namespace App\Tests\Venue;

use App\Entity\User;
use App\Tests\Security\Matrix\Actor;
use App\Tests\Security\Tooling\ApiTestCase;
use App\Tests\Security\Tooling\ApiTester;
use App\Tests\Security\World\MatrixWorld;

/**
 * Tests d'API du domaine « lieux » : ils partent du monde de référence de la matrice (associations
 * A et B, voir `World/VenueWorldContributor.php`) et s'adressent aux objets par leur nom.
 */
abstract class VenueApiTestCase extends ApiTestCase
{
    protected MatrixWorld $world;

    protected function setUp(): void
    {
        parent::setUp();
        $this->world = MatrixWorld::build($this->api, static::getContainer());
    }

    /**
     * Identifiant d'un objet du monde (`venueA`, `mapA`, `locationRoomA`…).
     */
    protected function id(string $name): string
    {
        return (string) $this->world->scalar($name);
    }

    protected function actor(string $actor = Actor::GL): ApiTester
    {
        return $this->api->as($this->world->user($actor));
    }

    protected function user(string $actor): User
    {
        return $this->world->user($actor);
    }

    /**
     * Éléments d'une collection de la dernière réponse (relus à chaque appel).
     *
     * @phpstan-impure
     *
     * @return list<array<string, mixed>>
     */
    protected function rows(string $key = 'member'): array
    {
        return $this->api->members($key);
    }

    protected static function s(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    protected static function int(mixed $value): int
    {
        self::assertIsInt($value);

        return $value;
    }

    /**
     * Liste d'objets imbriquée dans une réponse (`blockers`, `elements`, `equipment`…).
     *
     * @return list<array<string, mixed>>
     */
    protected static function items(mixed $value): array
    {
        self::assertIsArray($value);
        $items = [];
        foreach ($value as $item) {
            self::assertIsArray($item);
            $object = [];
            foreach ($item as $key => $field) {
                $object[(string) $key] = $field;
            }
            $items[] = $object;
        }

        return $items;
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
     * @return list<array<string, mixed>> lignes du journal d'audit pour cette action
     */
    protected function audit(string $action): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->api->em()->getConnection()->fetchAllAssociative('SELECT * FROM audit_log WHERE action = :action ORDER BY id', ['action' => $action]);

        return $rows;
    }
}

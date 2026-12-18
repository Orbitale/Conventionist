<?php

declare(strict_types=1);

namespace App\Tests\Volunteer;

use App\Tests\Event\EventApiTestCase;
use App\Tests\Security\Matrix\Actor;
use App\Tests\Security\Tooling\ApiTester;
use App\Tests\Volunteer\World\VolunteerWorldContributor;
use Symfony\Component\Mime\Email;

/**
 * Tests d'API du bénévolat : monde de référence des évènements, complété par celui du bénévolat.
 */
abstract class VolunteerApiTestCase extends EventApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (new VolunteerWorldContributor())->build($this->world);
    }

    protected function token(string $name): string
    {
        return (string) $this->world->scalar($name);
    }

    /**
     * @param array<string, mixed> $body
     */
    protected function link(string $action, array $body): ApiTester
    {
        $this->api->anonymous()->post('/api/public/volunteer-links/'.$action, $body);

        return $this->api;
    }

    /**
     * Colonne d'un objet du monde, relue en base.
     */
    protected function column(string $table, string $column, string $name): ?string
    {
        $value = $this->api->em()->getConnection()->fetchOne(\sprintf('SELECT %s FROM %s WHERE id = :id', $column, $table), ['id' => $this->id($name)]);

        return \is_scalar($value) && false !== $value ? (string) $value : null;
    }

    /**
     * @param array<string, scalar|null> $values
     */
    protected function set(string $table, string $name, array $values): void
    {
        $types = array_map(static fn (mixed $value): string => \is_bool($value) ? 'boolean' : 'string', $values);
        $this->api->em()->getConnection()->update($table, $values, ['id' => $this->id($name)], $types);
        $this->api->em()->clear();
    }

    /**
     * @return list<string> « adresse : objet » de chaque e-mail émis, triés
     */
    protected function sent(): array
    {
        $lines = array_map(static fn (Email $email): string => $email->getTo()[0]->getAddress().' : '.$email->getSubject(), $this->emails());
        sort($lines);

        return $lines;
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<string>
     */
    protected static function strings(array $rows, string $key): array
    {
        return array_map(static fn (array $row): string => self::str($row[$key] ?? null), $rows);
    }

    /**
     * Donnée d'un conflit 409.
     *
     * @return list<array<string, mixed>>
     */
    protected static function problemRows(ApiTester $api, string $key): array
    {
        return self::rows($api->json()[$key] ?? null);
    }

    protected function assign(string $shift, string $volunteer, bool $force = false, string $actor = Actor::GE): ApiTester
    {
        $this->actor($actor)->post('/api/volunteer-shifts/'.$this->id($shift).'/assignments', ['volunteerId' => $this->id($volunteer), 'forceAvailability' => $force]);

        return $this->api;
    }
}

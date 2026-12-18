<?php

declare(strict_types=1);

namespace App\Tests\Activity\World;

use App\Entity\Event;
use App\Entity\User;
use App\Tests\Security\World\MatrixWorld;

/**
 * Outils des contributeurs C3b : objets typés du monde, et états posés en SQL — les versions ne
 * bougent pas, un corps `version: 1` reste valable dans tous les états.
 */
final class HostedWorld
{
    public const string B_HOST = 'userHostB';

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    public static function object(MatrixWorld $world, string $name, string $class): object
    {
        $object = $world->get($name);
        if (!$object instanceof $class) {
            throw new \LogicException(\sprintf('« @%s » n\'est pas de la classe %s.', $name, $class));
        }

        return $object;
    }

    public static function event(MatrixWorld $world, string $name): Event
    {
        return self::object($world, $name, Event::class);
    }

    /**
     * Compte hors acteurs, créé une fois.
     */
    public static function account(MatrixWorld $world, string $name, string $email, string $displayName): User
    {
        if (!$world->has($name)) {
            $world->set($name, $world->api->createUser($email, displayName: $displayName));
        }

        return self::object($world, $name, User::class);
    }

    public static function sql(\DateTimeImmutable $instant): string
    {
        return $instant->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
    }

    /**
     * @param array<string, string|int|bool|null> $values
     */
    public static function update(MatrixWorld $world, string $table, string $name, array $values): void
    {
        $types = array_map(static fn (string|int|bool|null $v): string => \is_bool($v) ? 'boolean' : (\is_int($v) ? 'integer' : 'string'), $values);
        $world->em()->getConnection()->update($table, $values, ['id' => $world->scalar($name)], $types);
    }

    /**
     * `activityA` n'a plus aucune séance (ni inscrit).
     */
    public static function deleteSessionsOfActivityA(MatrixWorld $world): void
    {
        $connection = $world->em()->getConnection();
        $activity = ['activity' => $world->scalar('activityA')];
        $connection->executeStatement('DELETE FROM registration WHERE session_id IN (SELECT id FROM session WHERE activity_id = :activity)', $activity);
        $connection->executeStatement('DELETE FROM session WHERE activity_id = :activity', $activity);
    }

    /**
     * `sessionA` a commencé il y a une demi-heure.
     */
    public static function startSessionA(MatrixWorld $world): void
    {
        self::update($world, 'session', 'sessionA', ['starts_at' => self::sql($world->now()->modify('-30 minutes')), 'ends_at' => self::sql($world->now()->modify('+90 minutes'))]);
    }

    /**
     * États d'évènement communs aux fichiers C3b ; faux si l'état n'en est pas un.
     */
    public static function eventState(MatrixWorld $world, string $state): bool
    {
        $values = match ($state) {
            'event_draft' => ['status' => 'draft'],
            'event_archived' => ['status' => 'archived'],
            'schedule_unpublished' => ['schedule_published' => false],
            'hosts_cannot_manage' => ['hosts_manage_registrations' => false],
            default => null,
        };
        if (null === $values) {
            return false;
        }
        self::update($world, 'event', 'eventA', $values);

        return true;
    }
}

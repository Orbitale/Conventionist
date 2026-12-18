<?php

declare(strict_types=1);

namespace App\State\Registration;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\Pagination;
use ApiPlatform\State\Pagination\TraversablePaginator;
use App\ApiResource\Registration\RegistrantForManager;
use App\Entity\Event;
use App\State\Event\Api;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Inscriptions actives d'un évènement regroupées par personne (INS-12) : compte, ou adresse d'une
 * inscription sans compte. Les ajouts manuels, sans personne identifiée, n'y figurent pas.
 */
final readonly class RegistrantList
{
    private const string GROUPS = <<<'SQL'
        SELECT people.*, EXISTS (
                   SELECT 1 FROM registration_block b LEFT JOIN app_user bu ON bu.id = b.user_id
                   WHERE b.event_id = :event AND COALESCE(bu.email, b.email_canonical) = people.email) AS blocked
        FROM (
            SELECT r.user_id, COALESCE(u.email, r.email_canonical) AS email,
                   (ARRAY_AGG(r.name ORDER BY r.created_at DESC, r.id DESC))[1] AS name,
                   COUNT(*) AS registrations, SUM(r.party_size) AS seats
            FROM registration r
            JOIN session s ON s.id = r.session_id
            LEFT JOIN app_user u ON u.id = r.user_id
            WHERE s.event_id = :event AND u.deleted_at IS NULL
              AND (r.user_id IS NOT NULL OR r.email_canonical IS NOT NULL)
              AND (r.status = 'confirmed' OR (r.status = 'pending' AND r.confirm_before > :now))
            GROUP BY r.user_id, COALESCE(u.email, r.email_canonical)
            HAVING BOOL_OR(LOWER(r.name) LIKE :search) OR COALESCE(u.email, r.email_canonical) LIKE :search
        ) people
        SQL;

    public function __construct(private Connection $connection, private Pagination $pagination, private ClockInterface $clock)
    {
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return TraversablePaginator<RegistrantForManager>
     */
    public function page(Event $event, Operation $operation, array $context): TraversablePaginator
    {
        $limit = $this->pagination->getLimit($operation, $context);
        $parameters = [
            'event' => $event->id->toRfc4122(),
            'now' => $this->clock->now(),
            'search' => self::pattern(trim(Api::request($context)->query->getString('search'))),
        ];
        $types = ['now' => Types::DATETIMETZ_IMMUTABLE];
        /** @var int|string $total */
        $total = $this->connection->fetchOne('SELECT COUNT(*) FROM ('.self::GROUPS.') counted', $parameters, $types);
        /** @var list<array{user_id: string|null, email: string, name: string, registrations: int|string, seats: int|string, blocked: bool}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            self::GROUPS.\sprintf(' ORDER BY name ASC, email ASC LIMIT %d OFFSET %d', $limit, $this->pagination->getOffset($operation, $context)),
            $parameters,
            $types,
        );

        return new TraversablePaginator(new \ArrayIterator(array_map(static fn (array $row): RegistrantForManager => new RegistrantForManager(
            name: $row['name'],
            registrationCount: (int) $row['registrations'],
            seatCount: (int) $row['seats'],
            blocked: $row['blocked'],
            userId: null === $row['user_id'] ? null : Uuid::fromString($row['user_id']),
            email: $row['email'],
        ), $rows)), $this->pagination->getPage($context), $limit, (int) $total);
    }

    /**
     * Motif `LIKE` d'une recherche, sans joker venu de la saisie.
     */
    public static function pattern(string $search): string
    {
        return '%'.addcslashes(mb_strtolower(mb_substr($search, 0, 100)), '%_\\').'%';
    }
}

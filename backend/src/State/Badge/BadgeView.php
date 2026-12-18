<?php

declare(strict_types=1);

namespace App\State\Badge;

use App\ApiResource\Badge\BadgeEntryForManager;
use App\ApiResource\Badge\BadgeTypeForManager;
use App\Entity\BadgeEntry;
use App\Entity\BadgeType;
use App\Entity\Event;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Représentations des types et des entrées de badge. `lastGeneratedAt` est enregistrée mais pas
 * exposée : le suivi d'impression est en R2 (BADGE-07).
 */
final readonly class BadgeView
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /**
     * Types d'un évènement, les deux types fournis d'abord.
     *
     * @return list<BadgeTypeForManager>
     */
    public function types(Event $event): array
    {
        /** @var list<BadgeType> $types */
        $types = $this->em->createQueryBuilder()->select('t')->from(BadgeType::class, 't')
            ->where('t.event = :event')->setParameter('event', $event)
            ->orderBy('t.position', 'ASC')->addOrderBy('t.id', 'ASC')
            ->getQuery()->getResult();
        $counts = $this->counts($types);

        return array_map(fn (BadgeType $type): BadgeTypeForManager => $this->view($type, $counts), $types);
    }

    public function type(BadgeType $type): BadgeTypeForManager
    {
        return $this->view($type, $this->counts([$type]));
    }

    public static function entry(BadgeEntry $entry): BadgeEntryForManager
    {
        return new BadgeEntryForManager($entry->id, $entry->badgeType->id, $entry->source, $entry->name, $entry->toRemove, $entry->toVerify, $entry->version, $entry->secondaryLine);
    }

    /**
     * @param array<string, array{int, int, int}> $counts
     */
    private function view(BadgeType $type, array $counts): BadgeTypeForManager
    {
        [$entries, $toRemove, $toVerify] = $counts[$type->id->toRfc4122()] ?? [0, 0, 0];

        return new BadgeTypeForManager($type->id, $type->event->id, $type->name, $type->printedLabel, $type->color, $type->kind, $type->format, $entries, $toRemove, $toVerify, $type->version, $type->logo?->id);
    }

    /**
     * @param list<BadgeType> $types
     *
     * @return array<string, array{int, int, int}> par type : entrées, à retirer, à vérifier
     */
    private function counts(array $types): array
    {
        if ([] === $types) {
            return [];
        }
        /** @var list<array{type: \Symfony\Component\Uid\Uuid|string, entries: int|string, toRemove: int|string|null, toVerify: int|string|null}> $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('IDENTITY(e.badgeType) AS type', 'COUNT(e.id) AS entries', 'SUM(CASE WHEN e.toRemove = true THEN 1 ELSE 0 END) AS toRemove', 'SUM(CASE WHEN e.toVerify = true THEN 1 ELSE 0 END) AS toVerify')
            ->from(BadgeEntry::class, 'e')->where('e.badgeType IN (:types)')->setParameter('types', $types)
            ->groupBy('e.badgeType')->getQuery()->getArrayResult();
        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row['type']] = [(int) $row['entries'], (int) $row['toRemove'], (int) $row['toVerify']];
        }

        return $counts;
    }
}

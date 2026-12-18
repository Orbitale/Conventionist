<?php

declare(strict_types=1);

namespace App\State\Badge;

use App\ApiResource\Badge\BadgeEntriesChange;
use App\Domain\Badge\BadgePerson;
use App\Domain\Badge\BadgeText;
use App\Domain\Badge\DuplicateRule;
use App\Domain\Badge\RosterEntry;
use App\Domain\Badge\RosterRule;
use App\Entity\Activity;
use App\Entity\BadgeEntry;
use App\Entity\BadgeType;
use App\Entity\Enum\BadgeEntrySource;
use App\Entity\Enum\BadgeKind;
use App\Entity\User;
use App\Entity\Volunteer;
use App\Security\Doctrine\Transaction;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Contenu des listes de badges. Toute écriture d'ensemble verrouille d'abord le type : deux
 * recalculs, ou un ajout et un dédoublonnage, se suivent au lieu de se mélanger.
 */
final readonly class BadgeEntries
{
    public function __construct(private EntityManagerInterface $em, private BadgePeople $people, private ClockInterface $clock)
    {
    }

    /**
     * Entrées d'un type dans l'ordre d'affichage et d'impression : nom sans accents ni casse, puis
     * ancienneté. Trié ici et non en base, dont l'ordre dépend de la configuration du serveur.
     *
     * @return list<BadgeEntry>
     */
    public function ordered(BadgeType $type): array
    {
        $entries = $this->all($type);
        $keys = [];
        foreach ($entries as $entry) {
            $keys[$entry->id->toRfc4122()] = BadgeText::sortKey($entry->name);
        }
        usort($entries, static fn (BadgeEntry $a, BadgeEntry $b): int => [$keys[$a->id->toRfc4122()], $a->id->toRfc4122()] <=> [$keys[$b->id->toRfc4122()], $b->id->toRfc4122()]);

        return $entries;
    }

    /**
     * Recalcul explicite (BADGE-02). Sans effet sur une liste libre. Les mises à jour du système
     * n'augmentent pas la version : elles ne périment pas un formulaire ouvert et ne comptent pas
     * comme une retouche.
     */
    public function refresh(BadgeType $type): BadgeEntriesChange
    {
        return $this->locked($type, function () use ($type): BadgeEntriesChange {
            $removed = $this->removeAnonymized($type);
            if (BadgeKind::Custom === $type->kind) {
                return new BadgeEntriesChange(0, $removed, 0);
            }
            $entries = array_map(static fn (BadgeEntry $entry): RosterEntry => new RosterEntry(
                $entry->id->toRfc4122(),
                self::personKey($entry),
                $entry->secondaryLine,
                $entry->toRemove,
                $entry->version > 1,
            ), $this->all($type));
            $change = RosterRule::reconcile($this->people->eligible($type->event, $type->kind), $entries);

            foreach ($change->add as $person) {
                $this->em->persist($this->fromPerson($type, $person, BadgeEntrySource::Automatic));
            }
            $connection = $this->em->getConnection();
            foreach ([[$change->flag, true], [$change->unflag, false]] as [$ids, $value]) {
                if ([] !== $ids) {
                    $connection->executeStatement('UPDATE badge_entry SET to_remove = :value WHERE id IN (:ids)', ['value' => $value, 'ids' => $ids], ['value' => ParameterType::BOOLEAN, 'ids' => ArrayParameterType::STRING]);
                }
            }
            foreach ($change->secondaryLines as $id => $line) {
                $connection->executeStatement('UPDATE badge_entry SET secondary_line = :line WHERE id = :id', ['line' => $line, 'id' => $id]);
            }

            return new BadgeEntriesChange(\count($change->add), $removed, \count($change->flag));
        });
    }

    /**
     * @param list<array{name: string, secondaryLine: string|null}> $rows
     */
    public function addRows(BadgeType $type, array $rows): BadgeEntriesChange
    {
        return $this->locked($type, function () use ($type, $rows): BadgeEntriesChange {
            $now = $this->clock->now();
            foreach ($rows as $row) {
                $entry = new BadgeEntry($type, BadgeEntrySource::Manual, $row['name'], $now);
                $entry->secondaryLine = $row['secondaryLine'];
                $this->em->persist($entry);
            }

            return new BadgeEntriesChange(\count($rows), 0, 0);
        });
    }

    /**
     * Ajout ponctuel depuis une population : une personne déjà ajoutée ainsi ne l'est pas deux fois.
     *
     * @param list<BadgePerson> $people
     */
    public function addPeople(BadgeType $type, array $people): BadgeEntriesChange
    {
        return $this->locked($type, function () use ($type, $people): BadgeEntriesChange {
            $known = array_flip(array_filter(array_map(self::personKey(...), $this->all($type)), is_string(...)));
            $new = array_filter($people, static fn (BadgePerson $person): bool => !isset($known[$person->key]));
            foreach ($new as $person) {
                $this->em->persist($this->fromPerson($type, $person, BadgeEntrySource::Manual));
            }

            return new BadgeEntriesChange(\count($new), 0, 0);
        });
    }

    /**
     * Sans effet sur un type fourni : ses entrées sont uniques par personne, deux homonymes y sont
     * deux personnes.
     */
    public function deduplicate(BadgeType $type): BadgeEntriesChange
    {
        return $this->locked($type, function () use ($type): BadgeEntriesChange {
            if (BadgeKind::Custom !== $type->kind) {
                return new BadgeEntriesChange(0, 0, 0);
            }
            $entries = $this->all($type);
            $redundant = array_flip(DuplicateRule::redundant(array_map(static fn (BadgeEntry $entry): array => [
                'id' => $entry->id->toRfc4122(),
                'name' => $entry->name,
                'secondaryLine' => $entry->secondaryLine,
                'personKey' => self::personKey($entry),
            ], $entries)));
            foreach ($entries as $entry) {
                if (isset($redundant[$entry->id->toRfc4122()])) {
                    $this->em->remove($entry);
                }
            }

            return new BadgeEntriesChange(0, \count($redundant), 0);
        });
    }

    /**
     * Copie des entrées d'un type vers une liste libre, sauf celles à retirer. À appeler dans la
     * transaction de l'appelant.
     */
    public function copy(BadgeType $from, BadgeType $to): void
    {
        $now = $this->clock->now();
        foreach ($this->all($from) as $entry) {
            if ($entry->toRemove) {
                continue;
            }
            $copy = new BadgeEntry($to, BadgeEntrySource::Manual, $entry->name, $now);
            $copy->secondaryLine = $entry->secondaryLine;
            $copy->volunteer = $entry->volunteer;
            $copy->hostUser = $entry->hostUser;
            $copy->hostActivity = $entry->hostActivity;
            $this->em->persist($copy);
        }
    }

    private static function personKey(BadgeEntry $entry): ?string
    {
        return match (true) {
            null !== $entry->volunteer => BadgePerson::key('volunteer', $entry->volunteer->id->toRfc4122()),
            null !== $entry->hostUser => BadgePerson::key('user', $entry->hostUser->getId()->toRfc4122()),
            null !== $entry->hostActivity => BadgePerson::key('activity', $entry->hostActivity->id->toRfc4122()),
            default => null,
        };
    }

    /**
     * @return list<BadgeEntry> de la plus ancienne à la plus récente, relues en base
     */
    private function all(BadgeType $type): array
    {
        /** @var list<BadgeEntry> $entries */
        $entries = $this->em->createQueryBuilder()->select('e')->from(BadgeEntry::class, 'e')
            ->where('e.badgeType = :type')->setParameter('type', $type)
            ->orderBy('e.createdAt', 'ASC')->addOrderBy('e.id', 'ASC')
            ->getQuery()->setHint(\Doctrine\ORM\Query::HINT_REFRESH, true)->getResult();

        return $entries;
    }

    private function fromPerson(BadgeType $type, BadgePerson $person, BadgeEntrySource $source): BadgeEntry
    {
        $entry = new BadgeEntry($type, $source, $person->name, $this->clock->now());
        $entry->secondaryLine = $person->secondaryLine;
        $entry->volunteer = null === $person->volunteerId ? null : $this->em->getReference(Volunteer::class, $person->volunteerId);
        $entry->hostUser = null === $person->userId ? null : $this->em->getReference(User::class, $person->userId);
        $entry->hostActivity = null === $person->activityId ? null : $this->em->getReference(Activity::class, $person->activityId);

        return $entry;
    }

    /**
     * Une fiche anonymisée ne laisse pas de nom sur un badge, quelle que soit la façon dont elle
     * l'a été (SEC-23).
     */
    private function removeAnonymized(BadgeType $type): int
    {
        return (int) $this->em->getConnection()->executeStatement(
            'DELETE FROM badge_entry WHERE badge_type_id = :type AND volunteer_id IN (SELECT id FROM volunteer WHERE anonymized_at IS NOT NULL)',
            ['type' => $type->id->toRfc4122()],
        );
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function locked(BadgeType $type, callable $work): mixed
    {
        return Transaction::run($this->em, function () use ($type, $work): mixed {
            if (false === $this->em->getConnection()->fetchOne('SELECT id FROM badge_type WHERE id = :id FOR UPDATE', ['id' => $type->id->toRfc4122()])) {
                throw new NotFoundHttpException('Not Found');
            }

            return $work();
        });
    }
}

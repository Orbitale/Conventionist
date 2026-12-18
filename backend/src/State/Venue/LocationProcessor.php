<?php

declare(strict_types=1);

namespace App\State\Venue;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\Common\VersionInput;
use App\ApiResource\Venue\CreateLocationInput;
use App\ApiResource\Venue\LocationNode;
use App\ApiResource\Venue\MoveLocationInput;
use App\ApiResource\Venue\UpdateLocationInput;
use App\Domain\Venue\Layout\LocationUsage;
use App\Domain\Venue\Layout\VenueLayout;
use App\Domain\Venue\Tree\LocationRules;
use App\Entity\Enum\LocationType;
use App\Entity\Location;
use App\Entity\LocationEquipment;
use App\Entity\Venue;
use App\Security\Doctrine\Transaction;
use App\Security\Http\Violations;
use App\State\Common\Operations;
use App\State\Common\SubjectProvider;
use App\State\Common\Versions;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Agencement d'un lieu (LIEU-04 à LIEU-06, LIEU-10) : ajouter, régler, déplacer, réordonner,
 * désactiver, supprimer un emplacement. Toute écriture d'agencement prend le verrou de ligne du
 * lieu : les rangs d'une fratrie restent cohérents sous concurrence.
 *
 * @implements ProcessorInterface<mixed, LocationNode|null>
 */
final readonly class LocationProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private SubjectProvider $subjects,
        private VenueLayout $layout,
        private LocationUsage $usage,
        private VenueViews $views,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ?LocationNode
    {
        $id = Operations::id($operation);
        if ('createLocation' === $id) {
            \assert($data instanceof CreateLocationInput);

            return $this->views->location($this->create($this->subjects->require(Venue::class, $uriVariables), $data));
        }

        $location = $this->subjects->require(Location::class, $uriVariables);
        switch ($id) {
            case 'updateLocation':
                \assert($data instanceof UpdateLocationInput);
                $this->update($location, $data);
                break;
            case 'moveLocation':
                \assert($data instanceof MoveLocationInput);
                $this->move($location, $data);
                break;
            case 'deactivateLocation':
            case 'activateLocation':
                \assert($data instanceof VersionInput);
                Versions::guarded($this->em, $location, $data->version, static function () use ($location, $id): void {
                    $location->active = 'activateLocation' === $id;
                });
                break;
            case 'deleteLocation':
                $this->delete($location);

                return null;
            default:
                throw new \LogicException(\sprintf('Opération inattendue : %s', $id));
        }

        return $this->views->location($location);
    }

    private function create(Venue $venue, CreateLocationInput $input): Location
    {
        return Transaction::run($this->em, function () use ($venue, $input): Location {
            $this->lock($venue);
            $parent = $this->parentFor($venue, $input->type, $input->parentId, null !== $input->parentId);
            $location = new Location($venue, $input->type, trim($input->name));
            $location->parent = $parent;
            $location->position = \count($this->layout->tree($venue)->childrenOf($parent));
            $this->em->persist($location);

            return $location;
        });
    }

    private function update(Location $location, UpdateLocationInput $input): void
    {
        $names = [];
        foreach ($input->equipment as $index => $item) {
            $key = mb_strtolower(trim($item->name));
            if (isset($names[$key])) {
                Violations::fail([\sprintf('equipment[%d].name', $index) => 'equipment.duplicate_name']);
            }
            $names[$key] = true;
        }

        Transaction::run($this->em, function () use ($location, $input): void {
            // La version est vérifiée et incrémentée par la base, même si seul le matériel change.
            Versions::bump($this->em->getConnection(), 'location', $location, $input->version, [
                'name' => trim($input->name),
                'capacity' => $input->capacity,
                'accessibility_notes' => VenueProcessor::text($input->accessibilityNotes),
            ]);
            $this->em->createQuery(\sprintf('DELETE FROM %s e WHERE e.location = :location', LocationEquipment::class))->setParameter('location', $location)->execute();
            foreach ($input->equipment as $item) {
                $equipment = new LocationEquipment($location, trim($item->name));
                $equipment->quantity = $item->quantity;
                $this->em->persist($equipment);
            }
        });
        $this->em->refresh($location);
    }

    /**
     * LIEU-04 : réordonner parmi les frères, ou déplacer vers un autre parent du même type que
     * l'actuel (un stand vers une autre salle, une salle vers un autre étage). Refusé si le
     * déplacement crée un chevauchement de créneaux (PROG-R2).
     */
    private function move(Location $location, MoveLocationInput $input): void
    {
        $venue = $location->venue;
        $changesParent = null !== $input->parentId && (null === $location->parent || !$input->parentId->equals($location->parent->id));

        Transaction::run($this->em, function () use ($location, $venue, $input, $changesParent): void {
            if ($changesParent) {
                // Le programme se modifie sous le verrou de l'évènement (SEC-14) : pris ici aussi, et avant
                // celui du lieu, aucun créneau ne s'ajoute entre le contrôle et le déplacement.
                $this->em->getConnection()->executeQuery("SELECT id FROM event WHERE venue_id = :venue AND status <> 'archived' ORDER BY id FOR UPDATE", ['venue' => $venue->id->toRfc4122()]);
            }
            $this->lock($venue);
            $newParent = $changesParent ? $this->parentFor($venue, $location->type, $input->parentId, true) : $location->parent;
            $tree = $this->layout->tree($venue);

            if ($changesParent && null !== $newParent) {
                $overlaps = $this->usage->overlapsAfterMove($tree->subtreeOf($location), [$newParent, ...$tree->ancestorsOf($newParent)], $tree);
                if (!$overlaps->isEmpty()) {
                    throw $overlaps->conflict('slot_overlap', 'Ce déplacement crée un chevauchement de créneaux.');
                }
            }

            $oldParent = $location->parent;
            $siblings = array_values(array_filter($tree->childrenOf($newParent), static fn (Location $l): bool => !$l->id->equals($location->id)));
            $position = min($input->position, \count($siblings));

            Versions::bump($this->em->getConnection(), 'location', $location, $input->version, ['parent_id' => $newParent?->id->toRfc4122(), 'position' => $position]);

            array_splice($siblings, $position, 0, [$location]);
            $this->layout->reindex($siblings);
            if ($changesParent) {
                $this->layout->reindex(array_values(array_filter($tree->childrenOf($oldParent), static fn (Location $l): bool => !$l->id->equals($location->id))));
            }
        });
        $this->em->refresh($location);
    }

    /**
     * LIEU-06 : un emplacement inutilisé se supprime avec ses enfants inutilisés ; sinon le refus
     * liste ce qui le référence. S'il n'est plus référencé que par des évènements archivés, il ne
     * se supprime pas : le refus le dit (`archivedOnly`), l'interface propose de le désactiver.
     */
    private function delete(Location $location): void
    {
        $venue = $location->venue;

        $subtree = Transaction::run($this->em, function () use ($location, $venue): array {
            $this->lock($venue);
            $tree = $this->layout->tree($venue);
            $subtree = $tree->subtreeOf($tree->get($location->id->toRfc4122()) ?? $location);

            // Verrou des emplacements : créneau, poste ou élément de plan ne peut pas s'y rattacher
            // entre le contrôle et la suppression (leur clé étrangère attend le verrou).
            $connection = $this->em->getConnection();
            $ids = array_map(static fn (Location $l): string => $l->id->toRfc4122(), $subtree);
            $connection->executeQuery('SELECT id FROM location WHERE id IN (:ids) ORDER BY id FOR UPDATE', ['ids' => $ids], ['ids' => ArrayParameterType::STRING]);

            $usage = $this->usage->dependents($subtree, $tree);
            if (!$usage['blockers']->isEmpty()) {
                throw $usage['blockers']->conflict('has_dependents', 'Cet emplacement est utilisé.', ['archivedOnly' => $usage['archivedOnly']]);
            }

            // Enfants avant parents : la base n'a pas de cascade sur le parent.
            foreach (array_reverse($subtree) as $node) {
                $connection->executeStatement('DELETE FROM location WHERE id = :id', ['id' => $node->id->toRfc4122()]);
            }
            $this->layout->reindex(array_values(array_filter($tree->childrenOf($location->parent), static fn (Location $l): bool => !$l->id->equals($location->id))));

            return $subtree;
        });
        foreach ($subtree as $node) {
            $this->em->detach($node);
        }
    }

    /**
     * Parent d'un emplacement de ce type dans ce lieu (SEC-07) : aucun pour un étage, un étage du
     * lieu pour une salle, une salle du lieu pour un stand.
     */
    private function parentFor(Venue $venue, LocationType $type, ?\Symfony\Component\Uid\Uuid $parentId, bool $given): ?Location
    {
        $expected = LocationRules::parentType($type);
        if (null === $expected) {
            if ($given) {
                Violations::fail(['parentId' => 'location.parent_forbidden']);
            }

            return null;
        }
        if (null === $parentId) {
            Violations::fail(['parentId' => 'location.parent_required']);
        }
        $parent = $this->layout->locationOf($venue, $parentId);
        if (null === $parent) {
            Violations::fail(['parentId' => 'location.parent_not_found']);
        }
        if ($parent->type !== $expected) {
            Violations::fail(['parentId' => 'location.parent_wrong_type']);
        }

        return $parent;
    }

    private function lock(Venue $venue): void
    {
        $this->em->getConnection()->executeQuery('SELECT id FROM venue WHERE id = :id FOR UPDATE', ['id' => $venue->id->toRfc4122()]);
    }
}

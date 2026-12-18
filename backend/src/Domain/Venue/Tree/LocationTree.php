<?php

declare(strict_types=1);

namespace App\Domain\Venue\Tree;

use App\Entity\Location;

/**
 * Arbre des emplacements d'un lieu, chargé une fois : ordre d'agencement (LIEU-04 : « l'ordre
 * défini ici est l'ordre d'affichage partout »), noms complets (PLAN-09), ancêtres, descendants.
 * Calculs purs sur la liste fournie.
 */
final class LocationTree
{
    /** @var array<string, Location> */
    private array $byId = [];
    /** @var array<string, list<Location>> enfants ordonnés par identifiant de parent ('' = étages) */
    private array $children = [];
    /** @var array<string, int> rang de chaque emplacement dans le parcours préfixe */
    private array $rank = [];
    /** @var list<Location> */
    private array $ordered = [];

    /**
     * @param iterable<Location> $locations tous les emplacements d'un même lieu
     */
    public function __construct(iterable $locations)
    {
        foreach ($locations as $location) {
            $this->byId[$location->id->toRfc4122()] = $location;
            $this->children[$location->parent?->id->toRfc4122() ?? ''][] = $location;
        }
        foreach ($this->children as &$siblings) {
            usort($siblings, static fn (Location $a, Location $b): int => [$a->position, $a->id->toRfc4122()] <=> [$b->position, $b->id->toRfc4122()]);
        }
        unset($siblings);
        $this->walk('');
    }

    /**
     * @return list<Location> parcours préfixe : chaque étage, ses salles, leurs stands
     */
    public function ordered(): array
    {
        return $this->ordered;
    }

    public function get(string $id): ?Location
    {
        return $this->byId[$id] ?? null;
    }

    /**
     * Rang d'agencement (parcours préfixe), à partir de 0.
     */
    public function rank(Location $location): int
    {
        return $this->rank[$location->id->toRfc4122()] ?? \PHP_INT_MAX;
    }

    /**
     * @return list<Location> enfants directs, dans l'ordre d'agencement
     */
    public function childrenOf(?Location $location): array
    {
        return $this->children[$location?->id->toRfc4122() ?? ''] ?? [];
    }

    /**
     * @return list<Location> du parent direct jusqu'à l'étage
     */
    public function ancestorsOf(Location $location): array
    {
        $ancestors = [];
        for ($parent = $location->parent; null !== $parent; $parent = $parent->parent) {
            $ancestors[] = $this->byId[$parent->id->toRfc4122()] ?? $parent;
        }

        return $ancestors;
    }

    /**
     * @return list<Location> l'emplacement et tous ses descendants, parents avant enfants
     */
    public function subtreeOf(Location $location): array
    {
        $subtree = [$location];
        foreach ($this->childrenOf($location) as $child) {
            array_push($subtree, ...$this->subtreeOf($child));
        }

        return $subtree;
    }

    /**
     * Étage de l'emplacement (lui-même s'il est un étage).
     */
    public function floorOf(Location $location): Location
    {
        $ancestors = $this->ancestorsOf($location);

        return [] === $ancestors ? $location : $ancestors[array_key_last($ancestors)];
    }

    /**
     * « Étage › Salle › Stand ».
     */
    public function fullName(Location $location): string
    {
        $names = [$location->name];
        foreach ($this->ancestorsOf($location) as $ancestor) {
            array_unshift($names, $ancestor->name);
        }

        return implode(LocationRules::SEPARATOR, $names);
    }

    private function walk(string $parentId): void
    {
        foreach ($this->children[$parentId] ?? [] as $child) {
            $this->rank[$child->id->toRfc4122()] = \count($this->ordered);
            $this->ordered[] = $child;
            $this->walk($child->id->toRfc4122());
        }
    }
}

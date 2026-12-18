<?php

declare(strict_types=1);

namespace App\Domain\Venue\Numbering;

/**
 * Élément de plan vu par la numérotation (PLAN-07) : rien d'autre que ce dont l'algorithme a besoin.
 */
final readonly class PlacedElement
{
    /**
     * @param string       $id           identifiant de l'élément (dernier critère de tri)
     * @param string       $locationId   emplacement placé
     * @param list<string> $ancestorIds  ancêtres de l'emplacement dans l'agencement, du parent direct à l'étage
     * @param int          $floorRank    rang d'agencement de l'étage de l'emplacement
     * @param int          $locationRank rang d'agencement de l'emplacement (parcours préfixe du lieu)
     * @param float        $x            abscisse du point d'ancrage, de 0 à 1
     * @param float        $y            ordonnée du point d'ancrage, de 0 (haut) à 1 (bas)
     */
    public function __construct(
        public string $id,
        public string $locationId,
        public array $ancestorIds,
        public int $floorRank,
        public int $locationRank,
        public float $x,
        public float $y,
    ) {
    }
}

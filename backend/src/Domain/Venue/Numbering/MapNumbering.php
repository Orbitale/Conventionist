<?php

declare(strict_types=1);

namespace App\Domain\Venue\Numbering;

/**
 * Numérotation des éléments d'un plan (PLAN-06, PLAN-07). Seule implémentation de l'algorithme,
 * pure : elle ne dépend ni de la base ni de l'ordre dans lequel les éléments lui sont donnés.
 *
 * Renumérotation de 1 à N, dans un ordre de lecture « raisonnablement accessible » :
 *
 *  1. **Ancrage** : le point du marqueur, ou le centre de la boîte englobante du polygone.
 *  2. **Forêt** : le parent d'un élément est l'élément du plus proche ancêtre de son emplacement
 *     (dans l'agencement du lieu) qui est placé sur ce plan ; sans ancêtre placé, c'est une racine.
 *  3. **Parcours préfixe** : un conteneur est numéroté avant son contenu (l'étage, puis sa
 *     première salle, puis les stands de cette salle, puis la salle suivante…).
 *  4. **Entre frères ou racines**, dans l'ordre :
 *     a. l'ordre d'agencement de leur étage (les éléments du rez-de-chaussée avant ceux du 1er) ;
 *     b. la bande horizontale `floor(y × 20)` — 20 bandes de 5 % de la hauteur de l'image, de haut
 *        en bas : deux éléments à peu près à la même hauteur sont sur la même ligne de lecture ;
 *     c. `x` croissant — de gauche à droite dans la bande ;
 *     d. l'ordre d'agencement de l'emplacement ;
 *     e. l'identifiant de l'élément (départage stable).
 *
 * Propriétés (testées) : le résultat est une permutation de 1..N ; renuméroter deux fois ne change
 * rien ; le résultat ne dépend pas de l'ordre de création.
 */
final class MapNumbering
{
    public const int MIN = 1;
    public const int MAX = 9999;
    public const int BANDS = 20;

    /**
     * @param iterable<PlacedElement> $elements
     *
     * @return array<string, int> numéro de chaque élément, par identifiant d'élément
     */
    public static function renumber(iterable $elements): array
    {
        /** @var array<string, PlacedElement> $byLocation */
        $byLocation = [];
        foreach ($elements as $element) {
            $byLocation[$element->locationId] = $element;
        }

        /** @var array<string, list<PlacedElement>> $children enfants par identifiant d'élément parent ('' = racines) */
        $children = [];
        foreach ($byLocation as $element) {
            $parent = '';
            foreach ($element->ancestorIds as $ancestorId) {
                if (isset($byLocation[$ancestorId])) {
                    $parent = $byLocation[$ancestorId]->id;
                    break;
                }
            }
            $children[$parent][] = $element;
        }
        foreach ($children as &$siblings) {
            usort($siblings, static fn (PlacedElement $a, PlacedElement $b): int => self::sortKey($a) <=> self::sortKey($b));
        }
        unset($siblings);

        $numbers = [];
        $next = self::MIN;
        $visit = static function (string $parentId) use (&$visit, &$numbers, &$next, $children): void {
            foreach ($children[$parentId] ?? [] as $child) {
                $numbers[$child->id] = $next++;
                $visit($child->id);
            }
        };
        $visit('');

        return $numbers;
    }

    /**
     * Plus petit numéro libre (PLAN-06), ou nul si les 9999 numéros sont pris.
     *
     * @param iterable<int|null> $taken
     */
    public static function smallestFree(iterable $taken): ?int
    {
        $used = [];
        foreach ($taken as $number) {
            if (null !== $number) {
                $used[$number] = true;
            }
        }
        for ($candidate = self::MIN; $candidate <= self::MAX; ++$candidate) {
            if (!isset($used[$candidate])) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Bande horizontale d'une ordonnée : 0 en haut, 19 en bas (20 pour y = 1 exactement). L'arrondi
     * à 9 décimales évite qu'une valeur comme 0,15 tombe d'un côté ou de l'autre selon sa
     * représentation binaire.
     */
    public static function band(float $y): int
    {
        return (int) floor(round($y * self::BANDS, 9));
    }

    /**
     * @return array{int, int, float, int, string}
     */
    private static function sortKey(PlacedElement $element): array
    {
        return [$element->floorRank, self::band($element->y), round($element->x, 9), $element->locationRank, $element->id];
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Venue\Tree;

use App\Entity\Enum\LocationType;

/**
 * Forme de l'arbre des emplacements (FS §2, LIEU-04) : étage → salle → stand. Règle pure.
 */
final class LocationRules
{
    public const string SEPARATOR = ' › ';

    /**
     * Type que doit avoir le parent : aucun pour un étage, un étage pour une salle, une salle pour
     * un stand.
     */
    public static function parentType(LocationType $type): ?LocationType
    {
        return match ($type) {
            LocationType::Floor => null,
            LocationType::Room => LocationType::Floor,
            LocationType::Booth => LocationType::Room,
        };
    }

    public static function depth(LocationType $type): int
    {
        return match ($type) {
            LocationType::Floor => 0,
            LocationType::Room => 1,
            LocationType::Booth => 2,
        };
    }
}

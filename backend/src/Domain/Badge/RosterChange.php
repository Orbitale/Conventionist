<?php

declare(strict_types=1);

namespace App\Domain\Badge;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Ce que le recalcul doit écrire.
 */
#[Exclude]
final readonly class RosterChange
{
    /**
     * @param list<BadgePerson>          $add
     * @param list<string>               $flag           entrées à marquer « à retirer »
     * @param list<string>               $unflag         entrées redevenues éligibles
     * @param array<string, string|null> $secondaryLines nouvelle ligne secondaire par entrée jamais retouchée
     */
    public function __construct(
        public array $add,
        public array $flag,
        public array $unflag,
        public array $secondaryLines,
    ) {
    }
}

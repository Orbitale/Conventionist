<?php

declare(strict_types=1);

namespace App\Domain\Badge;

/**
 * Dédoublonnage d'une liste libre (BADGE-03). Deux entrées sont la même personne si leurs noms sont
 * identiques (casse et espaces ignorés) et si leurs lignes secondaires ne se contredisent pas
 * (identiques, ou l'une des deux vide). Deux homonymes rattachés à deux fiches ou comptes
 * différents, ou de lignes secondaires différentes, sont gardés : mieux vaut un badge en trop
 * qu'une personne sans badge.
 */
final class DuplicateRule
{
    /**
     * @param list<array{id: string, name: string, secondaryLine: string|null, personKey: string|null}> $entries de la plus ancienne à la plus récente
     *
     * @return list<string> identifiants à supprimer
     */
    public static function redundant(array $entries): array
    {
        $byName = [];
        foreach ($entries as $entry) {
            $byName[BadgeText::identityKey($entry['name'])][] = $entry;
        }

        $removed = [];
        foreach ($byName as $homonyms) {
            // Les entrées les plus complètes d'abord : ce sont elles qui restent.
            usort($homonyms, static fn (array $a, array $b): int => [null === $a['secondaryLine'], null === $a['personKey']] <=> [null === $b['secondaryLine'], null === $b['personKey']]);
            $kept = [];
            foreach ($homonyms as $entry) {
                if (array_any($kept, static fn (array $other): bool => self::same($entry, $other))) {
                    $removed[] = $entry['id'];
                } else {
                    $kept[] = $entry;
                }
            }
        }

        return $removed;
    }

    /**
     * @param array{secondaryLine: string|null, personKey: string|null, ...} $a
     * @param array{secondaryLine: string|null, personKey: string|null, ...} $b
     */
    private static function same(array $a, array $b): bool
    {
        if (null !== $a['personKey'] && null !== $b['personKey'] && $a['personKey'] !== $b['personKey']) {
            return false;
        }

        return null === $a['secondaryLine'] || null === $b['secondaryLine'] || BadgeText::identityKey($a['secondaryLine']) === BadgeText::identityKey($b['secondaryLine']);
    }
}

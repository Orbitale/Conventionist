<?php

declare(strict_types=1);

namespace App\Domain\Badge;

/**
 * Recalcul des entrées automatiques d'un type fourni (BADGE-02) : ajoute les personnes éligibles
 * qui manquent, marque « à retirer » les entrées qui ne le sont plus, sans rien supprimer ni
 * écraser une retouche. Un nom déjà enregistré n'est jamais changé ici (voir `toVerify`) ; la ligne
 * secondaire suit l'affectation tant que l'entrée n'a pas été modifiée à la main.
 */
final class RosterRule
{
    /**
     * @param list<BadgePerson> $eligible
     * @param list<RosterEntry> $entries
     */
    public static function reconcile(array $eligible, array $entries): RosterChange
    {
        $people = [];
        foreach ($eligible as $person) {
            $people[$person->key] ??= $person;
        }

        $known = $flag = $unflag = $lines = [];
        foreach ($entries as $entry) {
            $person = null === $entry->personKey ? null : ($people[$entry->personKey] ?? null);
            if (null === $person) {
                if (!$entry->toRemove) {
                    $flag[] = $entry->id;
                }
                continue;
            }
            $known[$person->key] = true;
            if ($entry->toRemove) {
                $unflag[] = $entry->id;
            }
            if (!$entry->retouched && $entry->secondaryLine !== $person->secondaryLine) {
                $lines[$entry->id] = $person->secondaryLine;
            }
        }

        return new RosterChange(array_values(array_diff_key($people, $known)), $flag, $unflag, $lines);
    }
}

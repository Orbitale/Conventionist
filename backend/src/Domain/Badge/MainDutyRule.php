<?php

declare(strict_types=1);

namespace App\Domain\Badge;

/**
 * Ligne secondaire d'un bénévole (BADGE-02) : son équipe principale, ou son poste s'il n'a pas
 * d'équipe. « Principal » = le plus de temps affecté ; à égalité, la première affectation.
 */
final class MainDutyRule
{
    /**
     * @param list<array{team: string|null, post: string, startsAt: \DateTimeImmutable, endsAt: \DateTimeImmutable}> $duties affectations actives
     */
    public static function label(array $duties): ?string
    {
        $seconds = $first = [];
        foreach ($duties as $duty) {
            $label = $duty['team'] ?? $duty['post'];
            $start = $duty['startsAt']->getTimestamp();
            $seconds[$label] = ($seconds[$label] ?? 0) + $duty['endsAt']->getTimestamp() - $start;
            $first[$label] = min($first[$label] ?? $start, $start);
        }
        $labels = array_map(strval(...), array_keys($seconds));
        usort($labels, static fn (string $a, string $b): int => [$seconds[$b], $first[$a], $a] <=> [$seconds[$a], $first[$b], $b]);

        return $labels[0] ?? null;
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Event;

use App\Domain\Schedule\OverlapRule;

/**
 * EVT-10, alerte `host_overlap` : un même compte anime deux séances non annulées dont les horaires
 * se recoupent strictement (deux séances adjacentes ne se recoupent pas).
 */
final class HostOverlapRule
{
    /**
     * @param list<array{id: string, startsAt: \DateTimeImmutable, endsAt: \DateTimeImmutable, hosts: list<string>}> $sessions
     *
     * @return list<array{host: string, first: string, second: string}> une entrée par (animateur, paire de séances), la plus ancienne d'abord
     */
    public static function detect(array $sessions): array
    {
        usort($sessions, static fn (array $a, array $b): int => [$a['startsAt'], $a['id']] <=> [$b['startsAt'], $b['id']]);

        $overlaps = [];
        $count = \count($sessions);
        for ($i = 0; $i < $count; ++$i) {
            for ($j = $i + 1; $j < $count; ++$j) {
                if ($sessions[$j]['startsAt'] >= $sessions[$i]['endsAt']) {
                    break;
                }
                if (!OverlapRule::timesIntersect($sessions[$i]['startsAt'], $sessions[$i]['endsAt'], $sessions[$j]['startsAt'], $sessions[$j]['endsAt'])) {
                    continue;
                }
                foreach (array_values(array_unique(array_intersect($sessions[$i]['hosts'], $sessions[$j]['hosts']))) as $host) {
                    $overlaps[] = ['host' => $host, 'first' => $sessions[$i]['id'], 'second' => $sessions[$j]['id']];
                }
            }
        }

        return $overlaps;
    }
}

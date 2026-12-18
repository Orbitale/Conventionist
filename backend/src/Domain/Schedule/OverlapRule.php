<?php

declare(strict_types=1);

namespace App\Domain\Schedule;

/**
 * PROG-R2 — deux créneaux d'un même évènement se chevauchent s'ils se recoupent dans le temps et
 * que (a) ils visent le même emplacement, ou (b) l'un vise un ancêtre de l'autre **et** le créneau
 * de l'ancêtre occupe tout l'emplacement. Des créneaux adjacents (fin = début) ne se chevauchent
 * pas. Les durées sont comparées en temps réel (instants), jamais en heure locale (RT-01).
 */
final class OverlapRule
{
    public static function timesIntersect(\DateTimeImmutable $startA, \DateTimeImmutable $endA, \DateTimeImmutable $startB, \DateTimeImmutable $endB): bool
    {
        return $startA < $endB && $startB < $endA;
    }

    public static function overlaps(SlotSpan $a, SlotSpan $b): bool
    {
        if (!self::timesIntersect($a->startsAt, $a->endsAt, $b->startsAt, $b->endsAt)) {
            return false;
        }

        return self::placesCollide($a, $b);
    }

    /**
     * La partie « emplacement » de la règle, sans tenir compte du temps.
     */
    public static function placesCollide(SlotSpan $a, SlotSpan $b): bool
    {
        if ($a->locationId() === $b->locationId()) {
            return true;
        }

        return ($a->exclusive && $a->isAbove($b)) || ($b->exclusive && $b->isAbove($a));
    }

    /**
     * Créneaux existants en conflit avec le candidat (lui-même exclu, par identifiant).
     *
     * @param iterable<SlotSpan> $existing
     *
     * @return list<SlotSpan>
     */
    public static function conflicts(SlotSpan $candidate, iterable $existing): array
    {
        $conflicts = [];
        foreach ($existing as $slot) {
            if ($slot->id !== $candidate->id && self::overlaps($candidate, $slot)) {
                $conflicts[] = $slot;
            }
        }

        return $conflicts;
    }
}

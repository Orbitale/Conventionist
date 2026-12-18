<?php

declare(strict_types=1);

namespace App\Domain\Volunteer;

use App\Domain\Event\ShiftStaffing;

/**
 * BENO-04 — « avons-nous assez de monde ? ». `pourvus` = affectations actives ; `manque` =
 * max(0, minimum − pourvus) ; tranches de 30 minutes par poste.
 *
 * @phpstan-type StaffedShift array{id: string, postId: string, startsAt: \DateTimeImmutable, endsAt: \DateTimeImmutable, minimum: int, assigned: int}
 */
final class Coverage
{
    public const string UNDERSTAFFED = 'understaffed';
    public const string SUFFICIENT = 'sufficient';
    public const string FULL = 'full';
    public const int SLICE_SECONDS = 1800;

    /**
     * Un créneau au maximum est `complet` ; sous le minimum, `en manque` ; sinon `suffisant`. Sans
     * maximum (« pas de plafond », BENO-R3), un créneau n'est jamais complet.
     */
    public static function status(int $minimum, ?int $maximum, int $assigned): string
    {
        return match (true) {
            $assigned < $minimum => self::UNDERSTAFFED,
            null !== $maximum && $assigned >= $maximum => self::FULL,
            default => self::SUFFICIENT,
        };
    }

    public static function hasRoom(?int $maximum, int $assigned): bool
    {
        return null === $maximum || $assigned < $maximum;
    }

    /**
     * Créneaux en manque, terminés exclus, par début croissant puis manque décroissant.
     *
     * @param list<StaffedShift> $shifts
     *
     * @return list<StaffedShift>
     */
    public static function understaffed(array $shifts, \DateTimeImmutable $now): array
    {
        $rows = array_values(array_filter($shifts, static fn (array $s): bool => $s['endsAt'] > $now && ShiftStaffing::missing($s['minimum'], $s['assigned']) > 0));
        usort($rows, static fn (array $a, array $b): int => [$a['startsAt'], ShiftStaffing::missing($b['minimum'], $b['assigned']), $a['id']] <=> [$b['startsAt'], ShiftStaffing::missing($a['minimum'], $a['assigned']), $b['id']]);

        return $rows;
    }

    /**
     * Tranches de 30 minutes, calées sur l'heure ronde et la demie : pour chaque poste, besoin et
     * pourvus sont les sommes des créneaux qui couvrent la tranche, même en partie. Une tranche
     * sans créneau n'est pas rendue.
     *
     * @param list<StaffedShift>      $shifts
     * @param \DateTimeImmutable|null $from   tranches commençant à partir de cet instant
     * @param \DateTimeImmutable|null $to     … et avant celui-ci
     *
     * @return list<array{postId: string, startsAt: \DateTimeImmutable, needed: int, filled: int}> par poste (ordre d'apparition) puis chronologiques
     */
    public static function slices(array $shifts, ?\DateTimeImmutable $from = null, ?\DateTimeImmutable $to = null): array
    {
        /** @var array<string, array<int, array{needed: int, filled: int}>> $byPost */
        $byPost = [];
        foreach ($shifts as $shift) {
            $end = min($shift['endsAt']->getTimestamp(), $to?->getTimestamp() ?? \PHP_INT_MAX);
            $first = intdiv($shift['startsAt']->getTimestamp(), self::SLICE_SECONDS) * self::SLICE_SECONDS;
            for ($slice = max($first, $from?->getTimestamp() ?? $first); $slice < $end; $slice += self::SLICE_SECONDS) {
                $cell = $byPost[$shift['postId']][$slice] ?? ['needed' => 0, 'filled' => 0];
                $byPost[$shift['postId']][$slice] = ['needed' => $cell['needed'] + $shift['minimum'], 'filled' => $cell['filled'] + $shift['assigned']];
            }
        }

        $slices = [];
        foreach ($byPost as $postId => $cells) {
            ksort($cells);
            foreach ($cells as $timestamp => $cell) {
                $slices[] = ['postId' => (string) $postId, 'startsAt' => new \DateTimeImmutable('@'.$timestamp)] + $cell;
            }
        }

        return $slices;
    }
}

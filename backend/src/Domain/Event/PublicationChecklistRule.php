<?php

declare(strict_types=1);

namespace App\Domain\Event;

/**
 * Listes de contrôle de publication (EVT-06, EVT-14). Codes stables, dans l'ordre d'affichage.
 */
final class PublicationChecklistRule
{
    public const string VENUE_SET = 'venue_set';
    public const string DATES_CONSISTENT = 'dates_consistent';
    public const string DESCRIPTION_SET = 'description_set';
    public const string SLUG_AVAILABLE = 'slug_available';
    public const string VISIBLE_SESSION = 'visible_session';

    /**
     * @return array<string, bool> code => satisfait
     */
    public static function eventItems(bool $hasVenue, \DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt, ?string $description, bool $slugAvailable): array
    {
        return [
            self::VENUE_SET => $hasVenue,
            self::DATES_CONSISTENT => $endsAt > $startsAt,
            self::DESCRIPTION_SET => self::hasText($description),
            self::SLUG_AVAILABLE => $slugAvailable,
        ];
    }

    /**
     * @return array<string, bool>
     */
    public static function scheduleItems(int $visiblePlannedSessions): array
    {
        return [self::VISIBLE_SESSION => $visiblePlannedSessions > 0];
    }

    /**
     * @param array<string, bool> $items
     */
    public static function isComplete(array $items): bool
    {
        return !\in_array(false, $items, true);
    }

    /**
     * Une description mise en forme vide (`<p> </p>`) ne compte pas.
     */
    public static function hasText(?string $html): bool
    {
        return null !== $html && '' !== trim(html_entity_decode(strip_tags($html)), " \t\n\r\0\x0B\u{00A0}");
    }
}

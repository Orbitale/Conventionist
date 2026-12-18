<?php

declare(strict_types=1);

namespace App\Domain\Badge;

/**
 * Plafonds des badges (SECURITY annexe A, SEC-16).
 */
final class BadgeLimits
{
    /** Badges par génération, vierges compris. */
    public const int PER_GENERATION = 500;
    /** Générations simultanées par instance. */
    public const int SIMULTANEOUS_GENERATIONS = 2;
    /** Durée maximale d'une génération, en secondes. */
    public const int GENERATION_SECONDS = 60;
    /** Import CSV : 1 Mo, 2 000 lignes, 2 colonnes. */
    public const int CSV_BYTES = 1024 * 1024;
    public const int CSV_LINES = 2000;
    public const int CSV_COLUMNS = 2;
    /** Erreurs de lignes détaillées dans une réponse (le total est toujours donné). */
    public const int CSV_REPORTED_ERRORS = 100;
    public const int TEXT_LENGTH = 120;
}

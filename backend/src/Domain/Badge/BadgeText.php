<?php

declare(strict_types=1);

namespace App\Domain\Badge;

use App\ApiResource\Common\Rules;
use Symfony\Component\String\UnicodeString;

/**
 * Textes d'un badge : toujours du texte brut sur une ligne (RT-02, SEC-08).
 */
final class BadgeText
{
    /** Caractères de contrôle (sauts de ligne compris) et caractères de direction Unicode. */
    private const string FORBIDDEN = Rules::NAME_CONTROL;

    /**
     * Mise en forme d'un texte saisi : forme composée (NFC), espaces réduits, extrémités coupées.
     */
    public static function line(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', new UnicodeString($text)->toString()));
    }

    /**
     * Texte facultatif : vide = absent.
     */
    public static function optional(?string $text): ?string
    {
        $line = null === $text ? '' : self::line($text);

        return '' === $line ? null : $line;
    }

    public static function isForbidden(?string $text): bool
    {
        return null !== $text && 1 === preg_match(self::FORBIDDEN, $text);
    }

    /**
     * Ce qui est réellement dessiné : aucun caractère de contrôle ni de direction, quelle que soit
     * l'origine du texte (un nom d'activité ou d'évènement ne passe pas par les règles des badges).
     */
    public static function printable(string $text): string
    {
        return self::line((string) preg_replace(self::FORBIDDEN, ' ', $text));
    }

    /**
     * Clé de tri et de recherche : sans accents ni casse, pour que « Émile » se range avec les E.
     */
    public static function sortKey(string $text): string
    {
        return new UnicodeString($text)->ascii()->lower()->toString();
    }

    /**
     * Clé de comparaison de deux personnes : casse et espaces ignorés, accents conservés.
     */
    public static function identityKey(?string $text): string
    {
        return mb_strtolower(self::line($text ?? ''));
    }
}

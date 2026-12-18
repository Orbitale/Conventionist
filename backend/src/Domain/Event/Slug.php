<?php

declare(strict_types=1);

namespace App\Domain\Event;

/**
 * Identifiant d'URL d'un évènement (EVT-04) : minuscules ASCII, chiffres et tirets.
 */
final class Slug
{
    public const string FALLBACK = 'evenement';

    public static function fromName(string $name): string
    {
        $ascii = \function_exists('transliterator_transliterate')
            ? (string) transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $name)
            : strtolower((string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name));
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($ascii)), '-');
        $slug = trim(substr($slug, 0, 100), '-');

        return '' === $slug ? self::FALLBACK : $slug;
    }

    /**
     * Début d'un texte mis en forme, en texte brut (résumé de la page d'accueil, PUB-01).
     */
    public static function summary(?string $html, int $length = 200): ?string
    {
        if (null === $html) {
            return null;
        }
        // Les éléments d'une liste se lisent à la suite : « Entrée libre, Restauration sur place ».
        $html = (string) preg_replace('~</li>\s*(?=<li\b)~i', ', ', $html);
        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '<br/>', '<br />', '</li>'], ' ', $html)))));
        if ('' === $text) {
            return null;
        }

        return mb_strlen($text) > $length ? rtrim(mb_substr($text, 0, $length - 1)).'…' : $text;
    }
}

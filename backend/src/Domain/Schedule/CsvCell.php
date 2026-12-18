<?php

declare(strict_types=1);

namespace App\Domain\Schedule;

/**
 * SEC-08 — une cellule d'export CSV commençant par `=`, `+`, `-`, `@`, une tabulation ou un retour
 * chariot est préfixée d'une apostrophe : un tableur ne l'interprète pas comme une formule.
 */
final class CsvCell
{
    public static function safe(string|int|null $value): string
    {
        $text = (string) $value;
        if ('' !== $text && \in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$text;
        }

        return $text;
    }

    /**
     * Ligne CSV (séparateur virgule, guillemets doublés, fin de ligne CRLF).
     *
     * @param list<string|int|null> $cells
     */
    public static function line(array $cells): string
    {
        $out = [];
        foreach ($cells as $cell) {
            $out[] = '"'.str_replace('"', '""', self::safe($cell)).'"';
        }

        return implode(',', $out)."\r\n";
    }
}

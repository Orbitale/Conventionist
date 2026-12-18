<?php

declare(strict_types=1);

namespace App\Domain\Badge;

use App\ApiResource\Common\Rules;

/**
 * Lecture d'un CSV de badges (BADGE-03, SEC-16) : 1 Mo, 2 000 lignes, UTF-8, 2 colonnes au plus
 * (nom, ligne secondaire). Séparateur reconnu : point-virgule, tabulation ou virgule. Une première
 * ligne d'en-tête (« nom », « name »…), les lignes vides et les cellules vides en fin de ligne
 * (tableurs) sont ignorées. Un nom ne contenant jamais de saut de ligne, une ligne du fichier est
 * une entrée : les erreurs désignent donc la ligne telle que l'affiche un éditeur.
 */
final class CsvReader
{
    private const array HEADERS = ['nom', 'noms', 'nom complet', 'nom et prenom', 'prenom et nom', 'name', 'full name'];

    /**
     * @throws CsvRejected
     */
    public static function read(string $bytes): CsvList
    {
        if (\strlen($bytes) > BadgeLimits::CSV_BYTES) {
            throw new CsvRejected(CsvRejected::TOO_LARGE);
        }
        if (str_starts_with($bytes, "\u{FEFF}")) {
            $bytes = substr($bytes, 3);
        }
        if (!mb_check_encoding($bytes, 'UTF-8') || str_contains($bytes, "\0")) {
            throw new CsvRejected(CsvRejected::NOT_UTF8);
        }

        $lines = array_filter(preg_split('/\r\n|\n|\r/', $bytes) ?: [], static fn (string $line): bool => '' !== trim($line, " \t;,"));
        $separator = self::separator($lines);
        $first = array_key_first($lines);
        if (null !== $first && \in_array(BadgeText::sortKey(BadgeText::line(self::cells($lines[$first], $separator)[0] ?? '')), self::HEADERS, true)) {
            unset($lines[$first]);
        }
        if ([] === $lines) {
            throw new CsvRejected(CsvRejected::EMPTY);
        }
        if (\count($lines) > BadgeLimits::CSV_LINES) {
            throw new CsvRejected(CsvRejected::TOO_MANY_LINES);
        }

        $rows = $errors = [];
        foreach ($lines as $index => $line) {
            if (1 === substr_count($line, '"') % 2) {
                $errors[] = ['line' => $index + 1, 'column' => null, 'code' => 'csv.unterminated_quote'];
                continue;
            }
            $cells = self::cells($line, $separator);
            if (\count($cells) > BadgeLimits::CSV_COLUMNS) {
                $errors[] = ['line' => $index + 1, 'column' => null, 'code' => 'csv.too_many_columns'];
                continue;
            }
            $name = BadgeText::line($cells[0] ?? '');
            $secondary = BadgeText::optional($cells[1] ?? null);
            $code = match (true) {
                '' === $name => ['name', 'name.blank'],
                mb_strlen($name) > BadgeLimits::TEXT_LENGTH => ['name', 'text.too_long'],
                1 === preg_match(Rules::NAME_FORBIDDEN, $name) => ['name', 'name.forbidden'],
                mb_strlen($secondary ?? '') > BadgeLimits::TEXT_LENGTH => ['secondaryLine', 'text.too_long'],
                BadgeText::isForbidden($secondary) => ['secondaryLine', 'name.forbidden'],
                default => null,
            };
            if (null !== $code) {
                $errors[] = ['line' => $index + 1, 'column' => $code[0], 'code' => $code[1]];
                continue;
            }
            $rows[] = ['name' => $name, 'secondaryLine' => $secondary];
        }

        return new CsvList($rows, $errors);
    }

    /**
     * Séparateur présent sur le plus de lignes ; à égalité : point-virgule, tabulation, virgule.
     *
     * @param array<int, string> $lines
     */
    private static function separator(array $lines): string
    {
        $best = ';';
        $most = 0;
        foreach ([';', "\t", ','] as $candidate) {
            $count = \count(array_filter($lines, static fn (string $line): bool => str_contains((string) preg_replace('/"[^"]*"/', '', $line), $candidate)));
            if ($count > $most) {
                [$best, $most] = [$candidate, $count];
            }
        }

        return $best;
    }

    /**
     * @return list<string>
     */
    private static function cells(string $line, string $separator): array
    {
        $cells = array_map(static fn (?string $cell): string => $cell ?? '', str_getcsv($line, $separator, '"', ''));
        while (\count($cells) > 1 && '' === trim($cells[array_key_last($cells)])) {
            array_pop($cells);
        }

        return $cells;
    }
}

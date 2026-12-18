<?php

declare(strict_types=1);

namespace App\Tests\Badge\Unit;

use App\Domain\Badge\CsvReader;
use App\Domain\Badge\CsvRejected;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CsvReaderTest extends TestCase
{
    #[DataProvider('files')]
    public function testAcceptedFormats(string $csv): void
    {
        $list = CsvReader::read($csv);

        self::assertSame([], $list->errors);
        self::assertSame([['name' => 'Zoé Œuvrard', 'secondaryLine' => 'Presse'], ['name' => 'Sacha', 'secondaryLine' => null]], $list->rows);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function files(): iterable
    {
        yield 'point-virgule' => ["Zoé Œuvrard;Presse\nSacha\n"];
        yield 'virgule, Windows' => ["Zoé Œuvrard,Presse\r\nSacha,\r\n"];
        yield 'tabulation' => ["Zoé Œuvrard\tPresse\nSacha"];
        yield 'BOM, en-tête, lignes vides, colonnes vides' => ["\u{FEFF}Nom;Fonction\n\n  Zoé   Œuvrard ;Presse;;\n;;\nSacha;;"];
        yield 'guillemets' => ["\"Zoé Œuvrard\";\"Presse\"\n\"Sacha\""];
        yield 'forme décomposée' => ["Zoe\u{0301} Œuvrard;Presse\nSacha"];
    }

    public function testQuotedSeparatorAndQuotes(): void
    {
        self::assertSame([['name' => 'Durand, Sacha', 'secondaryLine' => 'dit "Le Loup"']], CsvReader::read('"Durand, Sacha","dit ""Le Loup"""')->rows);
    }

    public function testEveryFaultyLineIsReported(): void
    {
        $list = CsvReader::read(implode("\n", ['Nom;Ligne', 'Sacha;Régie', ';Sans nom', 'a;b;c', '"ouvert;x', str_repeat('n', 121), 'www.spam.example', "Zoé;abc\u{202E}def", 'Zoé;'.str_repeat('x', 121)]));

        self::assertCount(1, $list->rows);
        self::assertSame([
            ['line' => 3, 'column' => 'name', 'code' => 'name.blank'],
            ['line' => 4, 'column' => null, 'code' => 'csv.too_many_columns'],
            ['line' => 5, 'column' => null, 'code' => 'csv.unterminated_quote'],
            ['line' => 6, 'column' => 'name', 'code' => 'text.too_long'],
            ['line' => 7, 'column' => 'name', 'code' => 'name.forbidden'],
            ['line' => 8, 'column' => 'secondaryLine', 'code' => 'name.forbidden'],
            ['line' => 9, 'column' => 'secondaryLine', 'code' => 'text.too_long'],
        ], $list->errors);
    }

    #[DataProvider('rejected')]
    public function testRejectedFiles(string $csv, string $code): void
    {
        try {
            CsvReader::read($csv);
            self::fail('Le fichier aurait dû être refusé.');
        } catch (CsvRejected $rejected) {
            self::assertSame($code, $rejected->violationCode);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function rejected(): iterable
    {
        yield 'vide' => ['', CsvRejected::EMPTY];
        yield 'en-tête seul' => ["Nom;Ligne\n", CsvRejected::EMPTY];
        yield 'Latin-1' => ["Zo\xE9", CsvRejected::NOT_UTF8];
        yield 'binaire' => ["a\0b", CsvRejected::NOT_UTF8];
        yield 'trop de lignes' => [str_repeat("a\n", 2001), CsvRejected::TOO_MANY_LINES];
        yield 'trop lourd' => [str_repeat('a', 1024 * 1024 + 1), CsvRejected::TOO_LARGE];
    }

    public function testLimitIsInclusive(): void
    {
        self::assertCount(2000, CsvReader::read("nom\n".str_repeat("a\n", 2000))->rows);
    }
}

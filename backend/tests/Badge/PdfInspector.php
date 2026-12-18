<?php

declare(strict_types=1);

namespace App\Tests\Badge;

use PHPUnit\Framework\Assert;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Examen d'un PDF par les outils de Poppler, indépendants de la bibliothèque qui l'a produit.
 */
final class PdfInspector
{
    public static function text(string $pdf): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', self::run('pdftotext', ['-', '-'], $pdf)));
    }

    /**
     * @return array{pages: int, a4: bool}
     */
    public static function info(string $pdf): array
    {
        $info = self::run('pdfinfo', ['-f', '1', '-l', '999', '-'], $pdf);
        preg_match('/^Pages:\s+(\d+)$/m', $info, $pages);
        $count = (int) ($pages[1] ?? 0);

        // 210 × 297 mm = 595,28 × 841,89 pt, page par page.
        return ['pages' => $count, 'a4' => $count === preg_match_all('/^Page\s+\d+ size:\s+595\.\d+ x 841\.\d+ pts \(A4\)$/m', $info)];
    }

    /**
     * @return list<string> polices, avec leurs trois drapeaux (incorporée, sous-ensemble, Unicode)
     */
    public static function fonts(string $pdf): array
    {
        $lines = \array_slice(explode("\n", trim(self::run('pdffonts', ['-'], $pdf))), 2);

        return array_map(static function (string $line): string {
            Assert::assertSame(1, preg_match('/^(?:[A-Z]{6}\+)?(\S+)\s.*\s(yes|no)\s+(yes|no)\s+(yes|no)\s+\d+\s+\d+$/', $line, $match), $line);

            return implode(' ', \array_slice($match, 1));
        }, $lines);
    }

    /**
     * Boîtes des mots, en millimètres depuis le coin supérieur gauche de leur page.
     *
     * @return list<array{page: int, word: string, x1: float, y1: float, x2: float, y2: float}>
     */
    public static function words(string $pdf): array
    {
        $document = new \DOMDocument();
        Assert::assertTrue($document->loadHTML('<?xml encoding="utf-8"?>'.self::run('pdftotext', ['-bbox', '-', '-'], $pdf), \LIBXML_NOERROR));
        $words = [];
        foreach ($document->getElementsByTagName('page') as $page => $node) {
            foreach ($node->getElementsByTagName('word') as $word) {
                $mm = static fn (string $name): float => (float) $word->getAttribute($name) * 25.4 / 72;
                $words[] = ['page' => (int) $page, 'word' => $word->textContent, 'x1' => $mm('xmin'), 'y1' => $mm('ymin'), 'x2' => $mm('xmax'), 'y2' => $mm('ymax')];
            }
        }

        return $words;
    }

    /**
     * @param list<string> $arguments
     */
    private static function run(string $tool, array $arguments, string $pdf): string
    {
        $path = new ExecutableFinder()->find($tool) ?? Assert::fail($tool.' est requis (paquet poppler-utils).');

        return new Process([$path, ...$arguments], input: $pdf)->mustRun()->getOutput();
    }
}

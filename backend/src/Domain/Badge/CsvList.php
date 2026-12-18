<?php

declare(strict_types=1);

namespace App\Domain\Badge;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Résultat de la lecture d'un CSV de badges : lignes valides et erreurs, ligne par ligne.
 */
#[Exclude]
final readonly class CsvList
{
    /**
     * @param list<array{name: string, secondaryLine: string|null}>     $rows
     * @param list<array{line: int, column: string|null, code: string}> $errors `line` : numéro dans le fichier, à partir de 1
     */
    public function __construct(public array $rows, public array $errors)
    {
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Badge;

/**
 * Fichier CSV refusé en bloc (encodage, taille, nombre de lignes, vide).
 */
final class CsvRejected extends \RuntimeException
{
    public const string TOO_LARGE = 'file.too_large';
    public const string NOT_UTF8 = 'csv.not_utf8';
    public const string TOO_MANY_LINES = 'csv.too_many_lines';
    public const string EMPTY = 'csv.empty';

    public function __construct(public readonly string $violationCode)
    {
        parent::__construct($violationCode);
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\File;

/**
 * Image refusée (SEC-10). `code` est le code de violation rendu au client (422, champ `file`).
 */
final class ImageRejected extends \RuntimeException
{
    public const string MISSING = 'file.missing';
    public const string TOO_LARGE = 'file.too_large';
    public const string UNSUPPORTED_TYPE = 'file.unsupported_type';
    public const string DIMENSIONS_TOO_LARGE = 'file.dimensions_too_large';
    public const string INVALID_IMAGE = 'file.invalid_image';

    public function __construct(public readonly string $violationCode)
    {
        parent::__construct($violationCode);
    }
}

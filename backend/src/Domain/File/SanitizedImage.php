<?php

declare(strict_types=1);

namespace App\Domain\File;

/**
 * Image réencodée par le serveur : seuls ces octets sont stockés et servis (SEC-10).
 */
final readonly class SanitizedImage
{
    public function __construct(
        public string $bytes,
        public string $mimeType,
        public int $width,
        public int $height,
    ) {
    }
}

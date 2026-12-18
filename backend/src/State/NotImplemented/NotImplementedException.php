<?php

declare(strict_types=1);

namespace App\State\NotImplemented;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Opération déclarée au contrat mais pas encore implémentée : 501 en `application/problem+json`.
 */
final class NotImplementedException extends HttpException
{
    public function __construct(string $operationName)
    {
        parent::__construct(501, \sprintf('L\'opération « %s » est déclarée au contrat d\'API mais n\'est pas encore implémentée.', $operationName));
    }
}

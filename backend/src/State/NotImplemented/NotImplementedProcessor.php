<?php

declare(strict_types=1);

namespace App\State\NotImplemented;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;

/**
 * Processor par défaut des opérations déclarées par le chantier CM : répond 501.
 *
 * @implements ProcessorInterface<mixed, never>
 */
final class NotImplementedProcessor implements ProcessorInterface
{
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): never
    {
        throw new NotImplementedException($operation->getName() ?? $operation::class);
    }
}

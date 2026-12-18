<?php

declare(strict_types=1);

namespace App\State\NotImplemented;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;

/**
 * Provider par défaut des opérations déclarées par le chantier CM (ARCHITECTURE §6.2) : répond
 * 501. Les chantiers de domaine le remplacent, opération par opération, sans changer les schémas.
 *
 * @implements ProviderInterface<object>
 */
final class NotImplementedProvider implements ProviderInterface
{
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): never
    {
        throw new NotImplementedException($operation->getName() ?? $operation::class);
    }
}

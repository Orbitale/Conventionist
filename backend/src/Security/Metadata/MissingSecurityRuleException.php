<?php

declare(strict_types=1);

namespace App\Security\Metadata;

final class MissingSecurityRuleException extends \LogicException
{
    public function __construct(
        public readonly string $resourceClass,
        public readonly string $operationName,
    ) {
        parent::__construct(\sprintf(
            'Refus par défaut (SEC-01) : l\'opération « %s » de la ressource « %s » ne déclare aucune règle `security`. '
            .'Déclarez une règle d\'accès, ou `security: "is_granted(\'PUBLIC_ACCESS\')"` pour une opération publique.',
            $operationName,
            $resourceClass,
        ));
    }
}

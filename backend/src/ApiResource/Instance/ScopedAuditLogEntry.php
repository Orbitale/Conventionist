<?php

declare(strict_types=1);

namespace App\ApiResource\Instance;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Instance\ScopedAuditLogProvider;

/**
 * Journal d'un lieu (LIEU-12) ou d'un évènement (EVT-15) : les entrées rattachées à cet objet,
 * vues par ceux qui le gèrent. Contrairement au journal complet (super-administrateur), l'adresse
 * cliente et la session n'y figurent pas (annexe B). Lecture seule, jamais mise en cache hors ligne.
 */
#[ApiResource(
    shortName: 'ScopedAuditLogEntry',
    operations: [
        new GetCollection(
            uriTemplate: '/venues/{id}/audit-logs',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listVenueAuditLogs', summary: 'Journal du lieu, le plus récent d\'abord'),
            security: Access::VENUE_MANAGE,
            name: 'venue_audit_logs_list',
            provider: ScopedAuditLogProvider::class,
            extraProperties: Deny::AS_NOT_FOUND + ['audit_scope' => 'venue'],
        ),
        new GetCollection(
            uriTemplate: '/events/{id}/audit-logs',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listEventAuditLogs', summary: 'Journal de l\'évènement, le plus récent d\'abord'),
            security: Access::EVENT_READ,
            name: 'event_audit_logs_list',
            provider: ScopedAuditLogProvider::class,
            extraProperties: Deny::AS_NOT_FOUND + ['audit_scope' => 'event'],
        ),
    ],
    headers: Strict::NO_OFFLINE_CACHE,
    normalizationContext: Strict::OUTPUT,
    strictQueryParameterValidation: true,
    parameters: [
        'from' => new QueryParameter(schema: ['type' => 'string', 'format' => 'date-time'], description: 'Début de période (inclus)'),
        'to' => new QueryParameter(schema: ['type' => 'string', 'format' => 'date-time'], description: 'Fin de période (exclue)'),
        'action' => new QueryParameter(schema: ['type' => 'string', 'maxLength' => 80], description: 'Code d\'action exact, ou préfixe terminé par un point'),
    ],
)]
final readonly class ScopedAuditLogEntry
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        #[ApiProperty(identifier: true, required: true)]
        public string $id,
        #[ApiProperty(required: true)]
        public \DateTimeImmutable $occurredAt,
        #[ApiProperty(required: true)]
        public string $action,
        /** Nom affiché de l'acteur, ou son pseudonyme stable si le compte est supprimé. */
        #[ApiProperty(required: true)]
        public ?string $actorName,
        #[ApiProperty(required: true)]
        public ?string $objectType,
        #[ApiProperty(required: true)]
        public ?string $objectId,
        #[ApiProperty(required: true, openapiContext: ['type' => 'object', 'additionalProperties' => true])]
        public array $data,
    ) {
    }
}

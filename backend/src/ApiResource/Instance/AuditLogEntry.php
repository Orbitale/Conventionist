<?php

declare(strict_types=1);

namespace App\ApiResource\Instance;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use App\Security\Http\Strict;
use App\State\Instance\AuditLogProvider;

/**
 * Journal d'audit complet (INST-07, SEC-12), lu par les seuls super-administrateurs (adresses
 * clientes comprises, annexe B). Lecture seule : aucune opération ne le modifie ni ne le supprime.
 * Jamais mis en cache hors ligne.
 */
#[ApiResource(
    shortName: 'AuditLogEntry',
    operations: [
        new GetCollection(
            uriTemplate: '/instance/audit-logs',
            openapi: new Operation(operationId: 'listAuditLogs', summary: 'Journal d\'audit : liste paginée, la plus récente d\'abord'),
            security: "is_granted('INSTANCE_ADMIN')",
            name: 'instance_audit_logs_list',
            provider: AuditLogProvider::class,
            parameters: [
                'from' => new QueryParameter(schema: ['type' => 'string', 'format' => 'date-time'], description: 'Début de période (inclus)'),
                'to' => new QueryParameter(schema: ['type' => 'string', 'format' => 'date-time'], description: 'Fin de période (exclue)'),
                'action' => new QueryParameter(schema: ['type' => 'string', 'maxLength' => 80], description: 'Code d\'action exact, ou préfixe terminé par un point (`auth.`)'),
                'actor' => new QueryParameter(schema: ['type' => 'string', 'format' => 'uuid'], description: 'Identifiant du compte acteur'),
            ],
        ),
    ],
    headers: Strict::NO_OFFLINE_CACHE,
    normalizationContext: Strict::OUTPUT,
    strictQueryParameterValidation: true,
)]
final readonly class AuditLogEntry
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
        /** Identifiant du compte acteur ; nul pour un anonyme ou un compte supprimé. */
        #[ApiProperty(required: true)]
        public ?string $actorId,
        /** Nom affiché de l'acteur, ou son pseudonyme stable si le compte est supprimé. */
        #[ApiProperty(required: true)]
        public ?string $actorName,
        #[ApiProperty(required: true)]
        public ?string $sessionId,
        #[ApiProperty(required: true)]
        public ?string $objectType,
        #[ApiProperty(required: true)]
        public ?string $objectId,
        #[ApiProperty(required: true)]
        public ?string $scopeType,
        #[ApiProperty(required: true)]
        public ?string $scopeId,
        #[ApiProperty(required: true)]
        public ?string $clientAddress,
        #[ApiProperty(required: true, openapiContext: ['type' => 'object', 'additionalProperties' => true])]
        public array $data,
        /** Nombre d'occurrences agrégées (échecs par adresse cliente et par heure). */
        #[ApiProperty(required: true)]
        public int $occurrences,
    ) {
    }
}

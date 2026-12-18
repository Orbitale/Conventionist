<?php

declare(strict_types=1);

namespace App\ApiResource\Instance;

use ApiPlatform\Metadata\ApiProperty;

/**
 * Objet géré, équipe dirigée ou activité d'un compte (INST-05).
 */
final readonly class AdminUserRelation
{
    public function __construct(
        /** Nature du lien : `venue_manager`, `event_manager`, `team_lead`, `activity_host`… */
        #[ApiProperty(required: true)]
        public string $kind,
        #[ApiProperty(required: true)]
        public string $objectType,
        #[ApiProperty(required: true)]
        public string $objectId,
        #[ApiProperty(required: true)]
        public string $label,
    ) {
    }
}

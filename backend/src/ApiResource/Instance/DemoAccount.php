<?php

declare(strict_types=1);

namespace App\ApiResource\Instance;

use ApiPlatform\Metadata\ApiProperty;

/**
 * Compte de démonstration public (DEMO-02) : jamais un super-administrateur.
 */
final readonly class DemoAccount
{
    public function __construct(
        /** Code de rôle : AD, GL, GE, RE, AN, BE, PA. */
        #[ApiProperty(required: true)]
        public string $role,
        #[ApiProperty(required: true)]
        public string $email,
        #[ApiProperty(required: true)]
        public string $password,
    ) {
    }
}

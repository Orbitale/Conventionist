<?php

declare(strict_types=1);

namespace App\ApiResource\Event;

use Symfony\Component\Uid\Uuid;

final readonly class AlertSubject
{
    public function __construct(
        /** `shift`, `session`, `user`. */
        public string $type,
        public Uuid $id,
        public string $label,
    ) {
    }
}

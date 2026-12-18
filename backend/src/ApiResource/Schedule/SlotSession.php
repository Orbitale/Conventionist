<?php

declare(strict_types=1);

namespace App\ApiResource\Schedule;

use App\Entity\Enum\ActivityType;
use App\Entity\Enum\SessionAccess;
use Symfony\Component\Uid\Uuid;

/**
 * Séance planifiée portée par un créneau, résumée pour le planning.
 */
final readonly class SlotSession
{
    /**
     * @param list<string> $hosts
     */
    public function __construct(
        public Uuid $id,
        public string $title,
        public ActivityType $activityType,
        public bool $visible,
        public SessionAccess $access,
        public bool $registrationsOpen,
        public int $seatsTaken,
        public array $hosts,
        public ?int $capacity = null,
    ) {
    }
}

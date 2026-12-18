<?php

declare(strict_types=1);

namespace App\ApiResource\Proposal;

use App\Entity\Enum\SessionStatus;
use Symfony\Component\Uid\Uuid;

final readonly class ProposalSessionRef
{
    public function __construct(
        public Uuid $id,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public string $locationFullName,
        public SessionStatus $status,
    ) {
    }
}

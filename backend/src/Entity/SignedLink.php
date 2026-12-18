<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Enum\SignedLinkPurpose;
use App\Repository\SignedLinkRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Lien signé (SEC-17) : jeton de 256 bits stocké haché, lié à un objet (inscription ou
 * candidature) et à un usage.
 */
#[ORM\Entity(repositoryClass: SignedLinkRepository::class)]
#[ORM\Table(name: 'signed_link')]
#[ORM\UniqueConstraint(name: 'uniq_signed_link_token_hash', columns: ['token_hash'])]
class SignedLink
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public ?Registration $registration = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public ?Volunteer $volunteer = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $usedAt = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $revokedAt = null;

    /** Pour la limite « 1 renvoi par heure » (INS-04, BEN-03). */
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $lastSentAt = null;

    public function __construct(
        #[ORM\Column(length: 64)]
        public string $tokenHash,
        #[ORM\Column(length: 30, enumType: SignedLinkPurpose::class)]
        public SignedLinkPurpose $purpose,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, columnDefinition: 'TIMESTAMP(0) WITH TIME ZONE NOT NULL CHECK ((registration_id IS NULL) <> (volunteer_id IS NULL))')]
        public \DateTimeImmutable $expiresAt,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
    }
}

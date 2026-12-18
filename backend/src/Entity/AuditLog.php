<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Entrée du journal d'audit (SEC-12) : qui, quoi, sur quel objet, quand, depuis quelle session.
 * Écrite uniquement par `App\Security\Audit\AuditLogger` ; jamais modifiée ni supprimée par l'API.
 *
 * `scopeType` / `scopeId` rattachent l'entrée à un évènement ou à un lieu pour les journaux
 * EVT-15 et LIEU-12. Les échecs sont agrégés par adresse cliente et par heure (`aggregateKey`,
 * `occurrences`).
 */
#[ORM\Entity]
#[ORM\Table(name: 'audit_log')]
#[ORM\Index(name: 'idx_audit_log_occurred', columns: ['occurred_at'])]
#[ORM\Index(name: 'idx_audit_log_action', columns: ['action', 'occurred_at'])]
#[ORM\Index(name: 'idx_audit_log_actor', columns: ['actor_id', 'occurred_at'])]
#[ORM\Index(name: 'idx_audit_log_scope', columns: ['scope_type', 'scope_id', 'occurred_at'])]
#[ORM\UniqueConstraint(name: 'uniq_audit_log_aggregate', columns: ['aggregate_key'])]
class AuditLog
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(options: ['default' => 1])]
    private int $occurrences = 1;

    /**
     * @param array<string, mixed> $data détails sans secret (ni mot de passe, ni jeton)
     */
    public function __construct(
        #[ORM\Column(length: 80)]
        private string $action,
        #[ORM\Column]
        private \DateTimeImmutable $occurredAt,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        private ?User $actor = null,
        /** Pseudonyme stable de l'acteur, seul conservé après la suppression du compte. */
        #[ORM\Column(length: 40, nullable: true)]
        private ?string $actorPseudonym = null,
        #[ORM\Column(type: UuidType::NAME, nullable: true)]
        private ?Uuid $sessionId = null,
        #[ORM\Column(length: 60, nullable: true)]
        private ?string $objectType = null,
        #[ORM\Column(length: 64, nullable: true)]
        private ?string $objectId = null,
        #[ORM\Column(length: 20, nullable: true)]
        private ?string $scopeType = null,
        #[ORM\Column(type: UuidType::NAME, nullable: true)]
        private ?Uuid $scopeId = null,
        #[ORM\Column(length: 45, nullable: true)]
        private ?string $clientAddress = null,
        #[ORM\Column(type: Types::JSON)]
        private array $data = [],
        #[ORM\Column(length: 64, nullable: true)]
        private ?string $aggregateKey = null,
    ) {
        $this->id = Uuid::v7();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getAction(): string
    {
        return $this->action;
    }

    public function getOccurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }

    public function getActor(): ?User
    {
        return $this->actor;
    }

    public function getActorPseudonym(): ?string
    {
        return $this->actorPseudonym;
    }

    public function getSessionId(): ?Uuid
    {
        return $this->sessionId;
    }

    public function getObjectType(): ?string
    {
        return $this->objectType;
    }

    public function getObjectId(): ?string
    {
        return $this->objectId;
    }

    public function getScopeType(): ?string
    {
        return $this->scopeType;
    }

    public function getScopeId(): ?Uuid
    {
        return $this->scopeId;
    }

    public function getClientAddress(): ?string
    {
        return $this->clientAddress;
    }

    /**
     * @return array<string, mixed>
     */
    public function getData(): array
    {
        return $this->data;
    }

    public function getOccurrences(): int
    {
        return $this->occurrences;
    }
}

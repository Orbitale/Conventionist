<?php

declare(strict_types=1);

namespace App\Entity;

use App\Account\Invitation\InvitationStatus;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Invitation à un rôle contextuel (ROL-04, SEC-22) : désignée par une adresse, sans lien avec un
 * compte tant qu'elle n'est pas acceptée par un compte connecté et vérifié à cette adresse.
 *
 * `type` est le code d'un `App\Account\Invitation\InvitationType` fourni par le domaine de l'objet
 * cible (gestionnaire de lieu, d'évènement, responsable d'équipe, co-animateur…).
 */
#[ORM\Entity]
#[ORM\Table(name: 'invitation')]
#[ORM\UniqueConstraint(name: 'uniq_invitation_token', columns: ['token_hash'])]
#[ORM\Index(name: 'idx_invitation_target', columns: ['type', 'target_id', 'status'])]
#[ORM\Index(name: 'idx_invitation_email', columns: ['email', 'status'])]
class Invitation
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(length: 10, enumType: InvitationStatus::class)]
    private InvitationStatus $status = InvitationStatus::Pending;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $acceptedBy = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $closedAt = null;

    public function __construct(
        #[ORM\Column(length: 40)]
        private string $type,
        #[ORM\Column(type: UuidType::NAME)]
        private Uuid $targetId,
        /** Nom de l'objet au moment de l'invitation, tronqué à 80 caractères (SEC-29). */
        #[ORM\Column(length: 80)]
        private string $targetLabel,
        /** Adresse saisie, sous forme canonique (SEC-23). */
        #[ORM\Column(length: 254)]
        private string $email,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        private ?User $inviter,
        #[ORM\Column(length: 64)]
        private string $tokenHash,
        #[ORM\Column]
        private \DateTimeImmutable $createdAt,
        #[ORM\Column]
        private \DateTimeImmutable $expiresAt,
    ) {
        $this->id = Uuid::v7();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getTargetId(): Uuid
    {
        return $this->targetId;
    }

    public function getTargetLabel(): string
    {
        return $this->targetLabel;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getInviter(): ?User
    {
        return $this->inviter;
    }

    public function getTokenHash(): string
    {
        return $this->tokenHash;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getStatus(): InvitationStatus
    {
        return $this->status;
    }

    public function isPending(\DateTimeImmutable $now): bool
    {
        return InvitationStatus::Pending === $this->status && $now < $this->expiresAt;
    }

    public function getAcceptedBy(): ?User
    {
        return $this->acceptedBy;
    }

    public function getClosedAt(): ?\DateTimeImmutable
    {
        return $this->closedAt;
    }

    public function accept(User $user, \DateTimeImmutable $at): void
    {
        $this->status = InvitationStatus::Accepted;
        $this->acceptedBy = $user;
        $this->closedAt = $at;
    }

    public function decline(\DateTimeImmutable $at): void
    {
        $this->status = InvitationStatus::Declined;
        $this->closedAt = $at;
    }

    public function revoke(\DateTimeImmutable $at): void
    {
        $this->status = InvitationStatus::Revoked;
        $this->closedAt = $at;
    }
}

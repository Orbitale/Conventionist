<?php

declare(strict_types=1);

namespace App\Entity;

use App\Account\Session\Transport;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Session (SEC-11) : jeton opaque de 256 bits dont seule l'empreinte est stockée.
 */
#[ORM\Entity]
#[ORM\Table(name: 'auth_session')]
#[ORM\UniqueConstraint(name: 'uniq_auth_session_token', columns: ['token_hash'])]
#[ORM\Index(name: 'idx_auth_session_user', columns: ['user_id'])]
class AuthSession
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $reauthenticatedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $lastActiveAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private User $user,
        #[ORM\Column(length: 64)]
        private string $tokenHash,
        #[ORM\Column(length: 3, enumType: Transport::class)]
        private Transport $transport,
        /** Description de l'appareil (navigateur / application), du texte brut. */
        #[ORM\Column(length: 120)]
        private string $device,
        #[ORM\Column]
        private \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
        $this->lastActiveAt = $createdAt;
        // La connexion vaut saisie récente du mot de passe (SEC-24).
        $this->reauthenticatedAt = $createdAt;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getTokenHash(): string
    {
        return $this->tokenHash;
    }

    public function getTransport(): Transport
    {
        return $this->transport;
    }

    public function getDevice(): string
    {
        return $this->device;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastActiveAt(): \DateTimeImmutable
    {
        return $this->lastActiveAt;
    }

    public function touch(\DateTimeImmutable $at): void
    {
        $this->lastActiveAt = $at;
    }

    public function getReauthenticatedAt(): ?\DateTimeImmutable
    {
        return $this->reauthenticatedAt;
    }

    public function markReauthenticated(?\DateTimeImmutable $at): void
    {
        $this->reauthenticatedAt = $at;
    }

    public function isRevoked(): bool
    {
        return null !== $this->revokedAt;
    }

    public function getRevokedAt(): ?\DateTimeImmutable
    {
        return $this->revokedAt;
    }

    public function revoke(\DateTimeImmutable $at): void
    {
        $this->revokedAt ??= $at;
    }
}

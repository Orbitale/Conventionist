<?php

declare(strict_types=1);

namespace App\Entity;

use App\Account\Token\AccountTokenPurpose;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Jeton de compte à usage unique, stocké haché (SEC-04) : vérification d'e-mail, réinitialisation,
 * invitation de compte (sans compte : le compte n'est créé qu'à l'acceptation, SEC-22), changement
 * d'e-mail et son annulation.
 */
#[ORM\Entity]
#[ORM\Table(name: 'account_token')]
#[ORM\UniqueConstraint(name: 'uniq_account_token_hash', columns: ['token_hash'])]
#[ORM\Index(name: 'idx_account_token_user', columns: ['user_id', 'purpose'])]
class AccountToken
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $usedAt = null;

    /**
     * @param array<string, mixed> $payload données propres à l'usage (nouvelle adresse, rôle initial…)
     */
    public function __construct(
        #[ORM\Column(length: 32, enumType: AccountTokenPurpose::class)]
        private AccountTokenPurpose $purpose,
        #[ORM\Column(length: 64)]
        private string $tokenHash,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
        private ?User $user,
        #[ORM\Column(type: Types::JSON)]
        private array $payload,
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

    public function getPurpose(): AccountTokenPurpose
    {
        return $this->purpose;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    /**
     * @return array<string, mixed>
     */
    public function getPayload(): array
    {
        return $this->payload;
    }

    public function getString(string $key): string
    {
        $value = $this->payload[$key] ?? '';

        return \is_string($value) ? $value : '';
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function isUsable(\DateTimeImmutable $now): bool
    {
        return null === $this->usedAt && $now < $this->expiresAt;
    }

    public function markUsed(\DateTimeImmutable $at): void
    {
        $this->usedAt = $at;
    }

    public function getUsedAt(): ?\DateTimeImmutable
    {
        return $this->usedAt;
    }
}

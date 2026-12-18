<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Second facteur TOTP d'un compte (SEC-26). Le secret est chiffré au repos ; les codes de secours
 * sont stockés hachés. `enabledAt` nul = activation en cours (secret affiché, pas encore confirmé).
 */
#[ORM\Entity]
#[ORM\Table(name: 'totp_credential')]
class TotpCredential
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $enabledAt = null;

    /** @var list<string> empreintes des codes de secours non utilisés */
    #[ORM\Column(type: Types::JSON)]
    private array $recoveryCodeHashes = [];

    /** Dernier pas de temps accepté : un même code ne sert qu'une fois. */
    #[ORM\Column(nullable: true)]
    private ?int $lastUsedTimestep = null;

    public function __construct(
        #[ORM\OneToOne]
        #[ORM\JoinColumn(nullable: false, unique: true, onDelete: 'CASCADE')]
        private User $user,
        #[ORM\Column(type: Types::TEXT)]
        private string $encryptedSecret,
        #[ORM\Column]
        private \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getEncryptedSecret(): string
    {
        return $this->encryptedSecret;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function isEnabled(): bool
    {
        return null !== $this->enabledAt;
    }

    public function getEnabledAt(): ?\DateTimeImmutable
    {
        return $this->enabledAt;
    }

    /**
     * @param list<string> $recoveryCodeHashes
     */
    public function enable(\DateTimeImmutable $at, array $recoveryCodeHashes): void
    {
        $this->enabledAt = $at;
        $this->recoveryCodeHashes = $recoveryCodeHashes;
    }

    /**
     * @return list<string>
     */
    public function getRecoveryCodeHashes(): array
    {
        return $this->recoveryCodeHashes;
    }

    public function consumeRecoveryCode(string $hash): bool
    {
        foreach ($this->recoveryCodeHashes as $index => $known) {
            if (hash_equals($known, $hash)) {
                $remaining = $this->recoveryCodeHashes;
                unset($remaining[$index]);
                $this->recoveryCodeHashes = array_values($remaining);

                return true;
            }
        }

        return false;
    }

    public function getLastUsedTimestep(): ?int
    {
        return $this->lastUsedTimestep;
    }

    public function setLastUsedTimestep(int $timestep): void
    {
        $this->lastUsedTimestep = $timestep;
    }
}

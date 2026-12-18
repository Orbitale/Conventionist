<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Compte (ARCHITECTURE §3.4, chantier C1).
 *
 * L'e-mail est toujours stocké sous sa forme canonique (SEC-23, `App\Account\Email\EmailCanonicalizer`),
 * avec une contrainte d'unicité en base. Les rôles globaux stockés sont `ROLE_ADMIN` et
 * `ROLE_SUPER_ADMIN` ; ils ne se modifient que par `App\Account\Role\GlobalRoleManager` (ROL-05).
 *
 * Un compte supprimé (CPT-06) est anonymisé en place : la ligne reste pour l'historique
 * (« Compte supprimé »), son adresse est libérée.
 */
#[ORM\Entity]
#[ORM\Table(name: 'app_user')]
#[ORM\UniqueConstraint(name: 'uniq_user_email', columns: ['email'])]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    public const string ROLE_USER = 'ROLE_USER';
    public const string ROLE_ADMIN = 'ROLE_ADMIN';
    public const string ROLE_SUPER_ADMIN = 'ROLE_SUPER_ADMIN';
    /** Rôles globaux stockés (les autres droits sont contextuels ou déduits). */
    public const array STORED_ROLES = [self::ROLE_ADMIN, self::ROLE_SUPER_ADMIN];
    public const string DELETED_DISPLAY_NAME = 'Compte supprimé';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(length: 254)]
    private string $email;

    #[ORM\Column(length: 120)]
    private string $displayName;

    /** Empreinte du mot de passe ; nulle pour un compte supprimé. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $password = null;

    /**
     * Rôles globaux stockés, en texte séparé par des virgules (filtrable par `LIKE`, INST-03).
     *
     * @var list<string>|null
     */
    #[ORM\Column(type: Types::SIMPLE_ARRAY, nullable: true)]
    private ?array $roles = null;

    #[ORM\Column(length: 5)]
    private string $locale;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $verifiedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $disabledAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $deletedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastLoginAt = null;

    /** Compte de démonstration, verrouillé en mode démonstration (DEMO-03). */
    #[ORM\Column(options: ['default' => false])]
    private bool $demo = false;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    private int $version = 1;

    /**
     * @param string $canonicalEmail adresse déjà mise en forme canonique (SEC-23)
     */
    public function __construct(string $canonicalEmail, string $displayName, string $locale, \DateTimeImmutable $createdAt)
    {
        $this->id = Uuid::v7();
        $this->email = $canonicalEmail;
        $this->displayName = $displayName;
        $this->locale = $locale;
        $this->createdAt = $createdAt;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    /**
     * @param string $canonicalEmail adresse déjà mise en forme canonique (SEC-23)
     */
    public function setEmail(string $canonicalEmail): void
    {
        $this->email = $canonicalEmail;
    }

    public function getUserIdentifier(): string
    {
        \assert('' !== $this->email);

        return $this->email;
    }

    public function getDisplayName(): string
    {
        return $this->displayName;
    }

    public function setDisplayName(string $displayName): void
    {
        $this->displayName = $displayName;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(?string $hashedPassword): void
    {
        $this->password = $hashedPassword;
    }

    /**
     * @return list<string> rôles globaux stockés, plus `ROLE_USER`
     */
    public function getRoles(): array
    {
        return array_values(array_unique([...$this->getStoredRoles(), self::ROLE_USER]));
    }

    /**
     * @return list<string> rôles globaux stockés seulement
     */
    public function getStoredRoles(): array
    {
        return $this->roles ?? [];
    }

    public function hasRole(string $role): bool
    {
        return \in_array($role, $this->roles ?? [], true);
    }

    public function isSuperAdmin(): bool
    {
        return $this->hasRole(self::ROLE_SUPER_ADMIN);
    }

    /**
     * Réservé à `GlobalRoleManager`, aux données d'exemple et aux usines de test (ROL-05).
     */
    public function grantRole(string $role): void
    {
        if (!\in_array($role, self::STORED_ROLES, true)) {
            throw new \InvalidArgumentException(\sprintf('Rôle global inconnu : %s', $role));
        }
        if (!$this->hasRole($role)) {
            $this->roles = [...$this->getStoredRoles(), $role];
        }
    }

    public function revokeRole(string $role): void
    {
        $roles = array_values(array_filter($this->getStoredRoles(), static fn (string $r): bool => $r !== $role));
        $this->roles = [] === $roles ? null : $roles;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function setLocale(string $locale): void
    {
        $this->locale = $locale;
    }

    public function isVerified(): bool
    {
        return null !== $this->verifiedAt;
    }

    public function getVerifiedAt(): ?\DateTimeImmutable
    {
        return $this->verifiedAt;
    }

    public function markVerified(\DateTimeImmutable $at): void
    {
        $this->verifiedAt ??= $at;
    }

    public function isDisabled(): bool
    {
        return null !== $this->disabledAt;
    }

    public function getDisabledAt(): ?\DateTimeImmutable
    {
        return $this->disabledAt;
    }

    public function disable(\DateTimeImmutable $at): void
    {
        $this->disabledAt ??= $at;
    }

    public function enable(): void
    {
        $this->disabledAt = null;
    }

    public function isDeleted(): bool
    {
        return null !== $this->deletedAt;
    }

    public function getDeletedAt(): ?\DateTimeImmutable
    {
        return $this->deletedAt;
    }

    /**
     * Un compte actif peut s'authentifier : vérifié, ni désactivé ni supprimé (SEC-04, ROL-07).
     */
    public function isActive(): bool
    {
        return $this->isVerified() && !$this->isDisabled() && !$this->isDeleted();
    }

    /**
     * Anonymisation en place à la suppression du compte (CPT-06).
     */
    public function anonymize(\DateTimeImmutable $at): void
    {
        $this->email = \sprintf('deleted-%s@deleted.invalid', $this->id->toRfc4122());
        $this->displayName = self::DELETED_DISPLAY_NAME;
        $this->password = null;
        $this->roles = null;
        $this->deletedAt = $at;
        $this->disabledAt ??= $at;
        $this->demo = false;
    }

    public function getLastLoginAt(): ?\DateTimeImmutable
    {
        return $this->lastLoginAt;
    }

    public function setLastLoginAt(\DateTimeImmutable $at): void
    {
        $this->lastLoginAt = $at;
    }

    public function isDemo(): bool
    {
        return $this->demo;
    }

    public function setDemo(bool $demo): void
    {
        $this->demo = $demo;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getVersion(): int
    {
        return $this->version;
    }
}

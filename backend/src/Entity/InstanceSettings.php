<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Réglages de l'instance (INST-02) : une seule ligne (`id` = 1). Cette ligne sert aussi de verrou
 * pour les invariants globaux (« au moins un super-administrateur actif », SEC-14).
 *
 * Le mode démonstration n'est PAS un réglage (DEMO-04) : variable d'environnement seulement.
 */
#[ORM\Entity]
#[ORM\Table(name: 'instance_settings')]
class InstanceSettings
{
    public const int SINGLETON_ID = 1;

    #[ORM\Id]
    #[ORM\Column]
    private int $id = self::SINGLETON_ID;

    #[ORM\Column(length: 254, nullable: true)]
    private ?string $contactEmail = null;

    /** Texte mis en forme, assaini à l'écriture (SEC-08). */
    #[ORM\Column(type: Types::TEXT)]
    private string $legalNotice = '';

    /** Texte mis en forme, assaini à l'écriture (SEC-08). */
    #[ORM\Column(type: Types::TEXT)]
    private string $privacyPolicy = '';

    #[ORM\Column(options: ['default' => true])]
    private bool $registrationOpen = true;

    /** Coupe-circuit du service worker (SEC-15) : faux = `serviceWorker: off`. */
    #[ORM\Column(options: ['default' => true])]
    private bool $serviceWorkerEnabled = true;

    /** Identifiant du fichier envoyé servant de logo (`StoredFile`, chantier CM) ; nul = pas de logo. */
    #[ORM\Column(type: UuidType::NAME, nullable: true)]
    private ?Uuid $logoFileId = null;

    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    private int $version = 1;

    public function __construct(
        #[ORM\Column(length: 120)]
        private string $name,
        #[ORM\Column(length: 5)]
        private string $defaultLocale,
        #[ORM\Column]
        private \DateTimeImmutable $updatedAt,
    ) {
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getDefaultLocale(): string
    {
        return $this->defaultLocale;
    }

    public function setDefaultLocale(string $defaultLocale): void
    {
        $this->defaultLocale = $defaultLocale;
    }

    public function getContactEmail(): ?string
    {
        return $this->contactEmail;
    }

    public function setContactEmail(?string $contactEmail): void
    {
        $this->contactEmail = $contactEmail;
    }

    public function getLegalNotice(): string
    {
        return $this->legalNotice;
    }

    public function setLegalNotice(string $sanitizedHtml): void
    {
        $this->legalNotice = $sanitizedHtml;
    }

    public function getPrivacyPolicy(): string
    {
        return $this->privacyPolicy;
    }

    public function setPrivacyPolicy(string $sanitizedHtml): void
    {
        $this->privacyPolicy = $sanitizedHtml;
    }

    public function isRegistrationOpen(): bool
    {
        return $this->registrationOpen;
    }

    public function setRegistrationOpen(bool $registrationOpen): void
    {
        $this->registrationOpen = $registrationOpen;
    }

    public function isServiceWorkerEnabled(): bool
    {
        return $this->serviceWorkerEnabled;
    }

    public function setServiceWorkerEnabled(bool $serviceWorkerEnabled): void
    {
        $this->serviceWorkerEnabled = $serviceWorkerEnabled;
    }

    public function getLogoFileId(): ?Uuid
    {
        return $this->logoFileId;
    }

    public function setLogoFileId(?Uuid $logoFileId): void
    {
        $this->logoFileId = $logoFileId;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function touch(\DateTimeImmutable $at): void
    {
        $this->updatedAt = $at;
    }

    public function getVersion(): int
    {
        return $this->version;
    }
}

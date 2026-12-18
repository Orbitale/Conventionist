<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Enum\RegistrationOrigin;
use App\Entity\Enum\RegistrationStatus;
use App\Repository\RegistrationRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Inscription à une séance (FS §4.8). Une inscription non annulée par personne (compte ou
 * e-mail canonique) et par séance : index uniques partiels ; un ajout manuel (`origin` ≠
 * public) ne porte ni compte ni e-mail canonique et n'occupe donc pas cette unicité (SEC-22).
 * La jauge est garantie en transaction avec verrou sur la séance.
 */
#[ORM\Entity(repositoryClass: RegistrationRepository::class)]
#[ORM\Table(name: 'registration')]
#[ORM\UniqueConstraint(name: 'uniq_registration_active_user', columns: ['session_id', 'user_id'], options: ['where' => '((user_id IS NOT NULL) AND (((status)::text = \'pending\'::text) OR ((status)::text = \'confirmed\'::text)))'])]
#[ORM\UniqueConstraint(name: 'uniq_registration_active_email', columns: ['session_id', 'email_canonical'], options: ['where' => '((email_canonical IS NOT NULL) AND (((status)::text = \'pending\'::text) OR ((status)::text = \'confirmed\'::text)))'])]
#[ORM\Index(name: 'idx_registration_session_status', columns: ['session_id', 'status'])]
#[ORM\Index(name: 'idx_registration_user', columns: ['user_id'])]
#[ORM\Index(name: 'idx_registration_email_canonical', columns: ['email_canonical'])]
class Registration
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    /** Verrou optimiste (FS RT-04). */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    public private(set) int $version = 1;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $user = null;

    #[ORM\Column(length: 254, nullable: true)]
    public ?string $emailCanonical = null;

    /** Contact saisi à la main par un gestionnaire (INS-08) ; ne rattache rien. */
    #[ORM\Column(length: 254, nullable: true)]
    public ?string $manualContact = null;

    /** Échéance de confirmation (15 min) ; au-delà, l'inscription ne compte plus (INS-02). */
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $confirmBefore = null;

    /** Présence pointée. */
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $checkedInAt = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $cancellationReason = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $cancelledAt = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $anonymizedAt = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        public Session $session,
        #[ORM\Column(length: 120)]
        public string $name,
        /** Effectif (personnes), accompagnants compris. */
        #[ORM\Column(columnDefinition: 'INT NOT NULL CHECK (party_size >= 1)')]
        public int $partySize,
        #[ORM\Column(length: 30, enumType: RegistrationStatus::class)]
        public RegistrationStatus $status,
        #[ORM\Column(length: 30, enumType: RegistrationOrigin::class)]
        public RegistrationOrigin $origin,
        #[ORM\Column(length: 5)]
        public string $locale,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
    }
}

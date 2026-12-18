<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Enum\VolunteerOrigin;
use App\Entity\Enum\VolunteerStatus;
use App\Repository\VolunteerRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Candidature / fiche bénévole d'un évènement (FS §4.9, §4.10). Une candidature active par
 * personne et par évènement (index uniques partiels) ; une fiche créée à la main n'occupe pas
 * l'unicité par e-mail (SEC-22).
 */
#[ORM\Entity(repositoryClass: VolunteerRepository::class)]
#[ORM\Table(name: 'volunteer')]
#[ORM\UniqueConstraint(name: 'uniq_volunteer_active_user', columns: ['event_id', 'user_id'], options: ['where' => '((user_id IS NOT NULL) AND (((status)::text = \'pending_confirmation\'::text) OR ((status)::text = \'pending\'::text) OR ((status)::text = \'accepted\'::text)))'])]
#[ORM\UniqueConstraint(name: 'uniq_volunteer_active_email', columns: ['event_id', 'email_canonical'], options: ['where' => '((email_canonical IS NOT NULL) AND ((origin)::text = \'public\'::text) AND (((status)::text = \'pending_confirmation\'::text) OR ((status)::text = \'pending\'::text) OR ((status)::text = \'accepted\'::text)))'])]
#[ORM\Index(name: 'idx_volunteer_event_status', columns: ['event_id', 'status'])]
class Volunteer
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

    #[ORM\Column(length: 30, nullable: true)]
    public ?string $phone = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $skills = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $message = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $availabilityComment = null;

    /** Jamais visibles du bénévole, ni de quiconque sur sa propre fiche. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $internalNotes = null;

    /** « Peu importe, placez-moi où il y a besoin » (BEN-01). */
    #[ORM\Column(options: ['default' => false])]
    public bool $anywhere = false;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $confirmBefore = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $decisionMessage = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $decidedAt = null;

    /** BENO-08 : la personne a demandé la suppression de sa fiche. */
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $deletionRequestedAt = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $anonymizedAt = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Event $event,
        #[ORM\Column(length: 120)]
        public string $name,
        #[ORM\Column(length: 30, enumType: VolunteerStatus::class)]
        public VolunteerStatus $status,
        #[ORM\Column(length: 30, enumType: VolunteerOrigin::class)]
        public VolunteerOrigin $origin,
        #[ORM\Column(length: 5)]
        public string $locale,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
    }
}

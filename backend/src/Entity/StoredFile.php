<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Enum\StoredFilePurpose;
use App\Repository\StoredFileRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Fichier envoyé (SEC-10) : image réencodée, stockée sous un nom aléatoire. Rattaché à un lieu
 * ou à un évènement (quota de 200 Mo chacun) ; ni l'un ni l'autre pour le logo d'instance.
 */
#[ORM\Entity(repositoryClass: StoredFileRepository::class)]
#[ORM\Table(name: 'stored_file')]
#[ORM\UniqueConstraint(name: 'uniq_stored_file_storage_name', columns: ['storage_name'])]
#[ORM\Index(name: 'idx_stored_file_venue', columns: ['venue_id'])]
#[ORM\Index(name: 'idx_stored_file_event', columns: ['event_id'])]
class StoredFile
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true)]
    public ?Venue $venue = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true)]
    public ?Event $event = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $uploadedBy = null;

    public function __construct(
        #[ORM\Column(length: 80)]
        public string $storageName,
        #[ORM\Column(length: 30, enumType: StoredFilePurpose::class)]
        public StoredFilePurpose $purpose,
        #[ORM\Column(length: 30)]
        public string $mimeType,
        #[ORM\Column]
        public int $width,
        #[ORM\Column]
        public int $height,
        /** Poids en octets, après réencodage. */
        #[ORM\Column(columnDefinition: 'INT NOT NULL CHECK (size > 0 AND NOT (venue_id IS NOT NULL AND event_id IS NOT NULL))')]
        public int $size,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
    }
}

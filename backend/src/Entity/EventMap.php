<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\EventMapRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Plan affiché par un évènement, ordonné (EVT-07, PLAN-11).
 */
#[ORM\Entity(repositoryClass: EventMapRepository::class)]
#[ORM\Table(name: 'event_map')]
#[ORM\UniqueConstraint(name: 'uniq_event_map_event_map', columns: ['event_id', 'map_id'])]
class EventMap
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    #[ORM\Column(options: ['default' => 0])]
    public int $position = 0;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Event $event,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        public VenueMap $map,
    ) {
        $this->id = Uuid::v7();
    }
}

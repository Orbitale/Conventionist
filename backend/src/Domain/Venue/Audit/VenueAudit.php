<?php

declare(strict_types=1);

namespace App\Domain\Venue\Audit;

use App\Domain\Venue\Audit\Ref\Ref;
use App\Entity\Location;
use App\Entity\User;
use App\Entity\Venue;
use App\Entity\VenueAuthorizedOrganizer;
use App\Entity\VenueManager;
use App\Entity\VenueMap;
use App\Security\Audit\AuditLogger;

/**
 * Journal du lieu (LIEU-12, SEC-12) : toutes les entrées du domaine sont rattachées au lieu, pour
 * être lues par ses gestionnaires. Codes : `venue.created`, `venue.deleted`,
 * `venue.duplicated`, `venue.manager.added`, `venue.manager.removed`, `venue.organizer.added`,
 * `venue.organizer.removed`, `venue.map.published`, `venue.map.unpublished`, `venue.map.deleted`,
 * `venue.map.duplicated`.
 */
final readonly class VenueAudit
{
    public function __construct(private AuditLogger $audit)
    {
    }

    /**
     * @param array<string, mixed> $data
     */
    public function log(string $action, Venue $venue, ?object $object = null, array $data = [], ?User $actor = null): void
    {
        $this->audit->log($action, self::ref($object ?? $venue), $data, self::ref($venue), $actor);
    }

    /**
     * Référence d'une entité du domaine pour le journal (voir `Ref`).
     */
    public static function ref(object $entity): Ref
    {
        return match (true) {
            $entity instanceof Venue => new \App\Domain\Venue\Audit\Ref\Venue($entity->id),
            $entity instanceof VenueMap => new \App\Domain\Venue\Audit\Ref\VenueMap($entity->id),
            $entity instanceof VenueManager => new \App\Domain\Venue\Audit\Ref\VenueManager($entity->id),
            $entity instanceof VenueAuthorizedOrganizer => new \App\Domain\Venue\Audit\Ref\VenueAuthorizedOrganizer($entity->id),
            $entity instanceof Location => new \App\Domain\Venue\Audit\Ref\Location($entity->id),
            default => throw new \InvalidArgumentException(\sprintf('Objet non journalisable : %s', $entity::class)),
        };
    }
}

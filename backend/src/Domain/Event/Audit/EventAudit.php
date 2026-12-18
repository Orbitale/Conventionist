<?php

declare(strict_types=1);

namespace App\Domain\Event\Audit;

use App\Entity\Event;
use App\Entity\Session;
use App\Entity\User;
use App\Security\Audit\AuditLogger;

/**
 * Journal de l'évènement (EVT-15, SEC-12) : toutes les entrées sont rattachées à l'évènement, pour
 * être lues par ses gestionnaires. Codes : `event.event.{created,published,unpublished,archived,
 * unarchived,rescheduled,venue_changed,anonymized,deleted}`, `event.schedule.{published,
 * unpublished,exported}`, `event.manager.{added,removed}`, `schedule.session.cancelled`.
 *
 * Utilisable par les autres domaines rattachés à un évènement : passer l'entité `Event` telle
 * quelle à `AuditLogger` laisserait le rattachement vide (voir `Ref\Ref`).
 */
final readonly class EventAudit
{
    public function __construct(private AuditLogger $audit)
    {
    }

    /**
     * @param Session|User|null    $object objet concerné ; nul : l'évènement lui-même
     * @param array<string, mixed> $data
     */
    public function log(string $action, Event $event, Session|User|null $object = null, array $data = [], ?User $actor = null): void
    {
        $subject = match (true) {
            null === $object => self::scope($event),
            $object instanceof Session => new Ref\Session($object->id),
            default => $object,
        };
        $this->audit->log($action, $subject, $data, self::scope($event), $actor);
    }

    public static function scope(Event $event): Ref\Event
    {
        return new Ref\Event($event->id);
    }
}

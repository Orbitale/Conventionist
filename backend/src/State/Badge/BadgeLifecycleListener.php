<?php

declare(strict_types=1);

namespace App\State\Badge;

use App\Entity\BadgeType;
use App\Entity\Enum\BadgeKind;
use App\Entity\Event;
use App\Entity\User;
use App\Entity\Volunteer;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;

/**
 * Ce que les autres objets entraînent sur les badges, dans la même transaction qu'eux :
 *
 *  - tout nouvel évènement reçoit ses deux types fournis (BADGE-02) — aucune lecture n'a à les
 *    créer (SEC-13) ;
 *  - une personne change de nom : son entrée automatique suit et devient « à vérifier » (BEN-05) ;
 *    un nom retouché par un gestionnaire n'est pas écrasé, seulement marqué ;
 *  - une fiche ou un évènement anonymisé ne laisse aucun nom dans les listes (SEC-23).
 */
#[AsEntityListener(event: Events::prePersist, method: 'eventCreated', entity: Event::class)]
#[AsEntityListener(event: Events::postUpdate, method: 'eventUpdated', entity: Event::class)]
#[AsEntityListener(event: Events::postUpdate, method: 'volunteerUpdated', entity: Volunteer::class)]
#[AsEntityListener(event: Events::postUpdate, method: 'userUpdated', entity: User::class)]
final readonly class BadgeLifecycleListener
{
    public function eventCreated(Event $event, PrePersistEventArgs $args): void
    {
        foreach ([
            [BadgeKind::Volunteer, 'Bénévoles', 'BÉNÉVOLE', '#0f62fe'],
            [BadgeKind::Host, 'Animateurs', 'ANIMATEUR', '#8a3ffc'],
        ] as $position => [$kind, $name, $label, $color]) {
            $type = new BadgeType($event, $name, $label, $color);
            $type->kind = $kind;
            $type->position = $position;
            $args->getObjectManager()->persist($type);
        }
    }

    public function eventUpdated(Event $event, PostUpdateEventArgs $args): void
    {
        if (null !== $event->anonymizedAt && isset($args->getObjectManager()->getUnitOfWork()->getEntityChangeSet($event)['anonymizedAt'])) {
            $args->getObjectManager()->getConnection()->executeStatement(
                'DELETE FROM badge_entry WHERE badge_type_id IN (SELECT id FROM badge_type WHERE event_id = :event)',
                ['event' => $event->id->toRfc4122()],
            );
        }
    }

    public function volunteerUpdated(Volunteer $volunteer, PostUpdateEventArgs $args): void
    {
        $connection = $args->getObjectManager()->getConnection();
        if (null !== $volunteer->anonymizedAt) {
            $connection->executeStatement('DELETE FROM badge_entry WHERE volunteer_id = :id', ['id' => $volunteer->id->toRfc4122()]);

            return;
        }
        $this->renamed($connection, 'volunteer_id', $volunteer->id->toRfc4122(), $args->getObjectManager()->getUnitOfWork()->getEntityChangeSet($volunteer)['name'] ?? null);
    }

    public function userUpdated(User $user, PostUpdateEventArgs $args): void
    {
        if (!$user->isDeleted()) {
            $this->renamed($args->getObjectManager()->getConnection(), 'host_user_id', $user->getId()->toRfc4122(), $args->getObjectManager()->getUnitOfWork()->getEntityChangeSet($user)['displayName'] ?? null);
        }
    }

    private function renamed(Connection $connection, string $column, string $id, mixed $change): void
    {
        [$old, $new] = \is_array($change) ? $change : [null, null];
        if (!\is_string($old) || !\is_string($new)) {
            return;
        }
        $connection->executeStatement(
            \sprintf("UPDATE badge_entry SET name = CASE WHEN name = :old THEN :new ELSE name END, to_verify = true, version = version + 1 WHERE %s = :id AND source = 'automatic' AND name <> :new", $column),
            ['old' => $old, 'new' => $new, 'id' => $id],
        );
    }
}

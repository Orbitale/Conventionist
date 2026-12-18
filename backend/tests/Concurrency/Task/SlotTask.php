<?php

declare(strict_types=1);

namespace App\Tests\Concurrency\Task;

use App\Entity\Activity;
use App\Entity\Event;
use App\Entity\Location;
use App\Entity\Session;
use App\Entity\TimeSlot;
use App\State\Event\Api;
use App\State\Schedule\SessionPlacement;
use App\Tests\Concurrency\ConcurrentTask;
use App\Tests\Security\Tooling\Services;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Container\ContainerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Une écriture du programme (SEC-14) par le service de placement, selon `action` :
 *  - `create`  : créneau sur `location`, de `from` à `to` (instants ISO), `exclusive` ;
 *  - `place`   : l'activité `activity` sur le créneau `slot` ;
 *  - `move`    : la séance `session` vers le créneau `slot`.
 */
final class SlotTask implements ConcurrentTask
{
    public function run(ContainerInterface $container, array $arguments): array
    {
        $em = Services::get($container, EntityManagerInterface::class);
        $placement = Services::get($container, SessionPlacement::class);
        $id = static fn (string $name): Uuid => Uuid::fromString((string) $arguments[$name]);

        // Lus avant la transaction, comme le ferait un voter : le placement ne doit pas s'y fier.
        $event = $em->find(Event::class, $id('event'));
        \assert(null !== $event);

        return Api::transaction($em, static function () use ($em, $placement, $arguments, $event, $id): array {
            switch ($arguments['action']) {
                case 'create':
                    $location = $em->find(Location::class, $id('location'));
                    \assert(null !== $location);
                    $slot = $placement->createSlot($event, $location, new \DateTimeImmutable((string) $arguments['from']), new \DateTimeImmutable((string) $arguments['to']), (bool) ($arguments['exclusive'] ?? true));

                    return ['slot' => $slot->id->toRfc4122()];

                case 'place':
                    $slot = $em->find(TimeSlot::class, $id('slot'));
                    $activity = $em->find(Activity::class, $id('activity'));
                    \assert(null !== $slot && null !== $activity);

                    return ['session' => $placement->place($slot, $activity)->id->toRfc4122()];

                case 'move':
                    $slot = $em->find(TimeSlot::class, $id('slot'));
                    $session = $em->find(Session::class, $id('session'));
                    \assert(null !== $slot && null !== $session);
                    $placement->move($session, $slot);

                    return ['session' => $session->id->toRfc4122()];

                default:
                    throw new \InvalidArgumentException('Action inconnue.');
            }
        });
    }
}

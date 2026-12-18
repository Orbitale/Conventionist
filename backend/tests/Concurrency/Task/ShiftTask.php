<?php

declare(strict_types=1);

namespace App\Tests\Concurrency\Task;

use App\Entity\Volunteer;
use App\Entity\VolunteerShift;
use App\State\Event\Api;
use App\State\Volunteer\ShiftAssigner;
use App\State\Volunteer\StaffingLock;
use App\Tests\Concurrency\ConcurrentTask;
use App\Tests\Security\Tooling\Services;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Container\ContainerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Une écriture de l'effectif bénévole (SEC-14, BENO-R3), selon `action` :
 *  - `assign`     : `volunteer` sur `shift` (`selfService` : par la personne elle-même) ;
 *  - `reschedule` : `shift` déplacé de `from` à `to`.
 */
final class ShiftTask implements ConcurrentTask
{
    public function run(ContainerInterface $container, array $arguments): array
    {
        $em = Services::get($container, EntityManagerInterface::class);
        $assigner = Services::get($container, ShiftAssigner::class);
        $lock = Services::get($container, StaffingLock::class);

        // Lus avant la transaction, comme le ferait un provider : l'affectation ne doit pas s'y fier.
        $shift = $em->find(VolunteerShift::class, Uuid::fromString((string) $arguments['shift']));
        \assert(null !== $shift);

        return Api::transaction($em, static function () use ($em, $assigner, $lock, $arguments, $shift): array {
            if ('reschedule' === $arguments['action']) {
                $lock->acquire($shift->event, $shift);
                $assigner->reschedule($shift, new \DateTimeImmutable((string) $arguments['from']), new \DateTimeImmutable((string) $arguments['to']));

                return ['shift' => $shift->id->toRfc4122()];
            }
            $volunteer = $em->find(Volunteer::class, Uuid::fromString((string) $arguments['volunteer']));
            \assert(null !== $volunteer);
            $lock->acquire($shift->event, $shift, $volunteer);

            return ['assignment' => $assigner->assign($shift, $volunteer, null, selfService: (bool) ($arguments['selfService'] ?? false))->id->toRfc4122()];
        });
    }
}

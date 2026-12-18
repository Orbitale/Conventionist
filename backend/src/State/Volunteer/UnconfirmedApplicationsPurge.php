<?php

declare(strict_types=1);

namespace App\State\Volunteer;

use App\Entity\Enum\VolunteerStatus;
use App\Entity\Volunteer;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/**
 * BEN-02, SEC-17 : une candidature non confirmée après 7 jours est supprimée, adresse comprise.
 */
#[Autoconfigure(public: true)]
#[AsPeriodicTask(frequency: '1 hour', jitter: 300)]
final readonly class UnconfirmedApplicationsPurge
{
    public function __construct(private EntityManagerInterface $em, private ClockInterface $clock)
    {
    }

    public function __invoke(): int
    {
        // La suppression SQL emporte souhaits, disponibilités et liens (clés étrangères en cascade).
        return (int) $this->em->createQuery(\sprintf('DELETE FROM %s v WHERE v.status = :unconfirmed AND v.confirmBefore <= :now', Volunteer::class))
            ->setParameter('unconfirmed', VolunteerStatus::PendingConfirmation)->setParameter('now', $this->clock->now(), Types::DATETIMETZ_IMMUTABLE)->execute();
    }
}

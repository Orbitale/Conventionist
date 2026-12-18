<?php

declare(strict_types=1);

namespace App\State\Registration;

use App\Entity\Enum\RegistrationStatus;
use App\Entity\Registration;
use App\Security\SignedLink\SignedLinks;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/**
 * Nettoyage : les demandes jamais confirmées sont effacées une fois leur lien périmé (personne n'a
 * prouvé l'adresse), et les liens signés échus sont purgés. Les places, elles, sont rendues dès
 * l'échéance de 15 minutes, à la lecture (INS-02) : rien ne dépend de cette tâche.
 */
#[AsPeriodicTask(frequency: '1 hour', jitter: 300)]
final readonly class RegistrationMaintenance
{
    public function __construct(private EntityManagerInterface $em, private SignedLinks $links, private ClockInterface $clock)
    {
    }

    /**
     * @return array{unconfirmed: int, links: int}
     */
    public function __invoke(): array
    {
        $limit = $this->clock->now()->sub(new \DateInterval(RegistrationBook::CONFIRM_LINK_LIFETIME));
        $unconfirmed = (int) $this->em->createQuery(\sprintf('DELETE FROM %s r WHERE r.status = :pending AND r.confirmBefore < :limit', Registration::class))
            ->setParameter('pending', RegistrationStatus::Pending)->setParameter('limit', $limit, Types::DATETIMETZ_IMMUTABLE)->execute();

        return ['unconfirmed' => $unconfirmed, 'links' => $this->links->purge()];
    }
}

<?php

declare(strict_types=1);

namespace App\State\Volunteer;

use App\Domain\Event\EventLifecycle;
use App\Entity\Event;
use App\State\Event\Api;
use Doctrine\ORM\EntityManagerInterface;

/**
 * SEC-14 : verrou de ligne sur l'évènement, pris avant toute décision sur l'effectif d'un créneau,
 * l'emploi du temps d'une personne ou l'unicité d'une candidature.
 *
 * Un seul verrou par évènement suffit à garantir ensemble la capacité d'un créneau **et** l'absence
 * de chevauchement d'une même personne sur deux créneaux différents, sans ordre de verrouillage à
 * respecter. Le programme verrouille la même ligne (`SessionPlacement::lock`) : décaler des
 * créneaux liés à une séance et affecter un bénévole ne peuvent donc pas se croiser non plus.
 *
 * `FOR NO KEY UPDATE` : exclut les autres verrous, sans gêner les insertions qui référencent
 * l'évènement.
 */
final readonly class StaffingLock
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /**
     * Prend le verrou, puis relit ces objets : ce qui a été chargé avant peut être périmé. À appeler
     * avant de les modifier. Un objet supprimé entre-temps, ou un évènement archivé, répond 404.
     */
    public function acquire(Event $event, object ...$reread): void
    {
        $connection = $this->em->getConnection();
        if (!$connection->isTransactionActive()) {
            throw new \LogicException('StaffingLock s\'utilise dans une transaction (Api::transaction).');
        }
        $status = $connection->fetchOne('SELECT status FROM event WHERE id = :id FOR NO KEY UPDATE', ['id' => $event->id->toRfc4122()]);
        if (!\is_string($status) || EventLifecycle::isReadOnly(\App\Entity\Enum\EventStatus::from($status))) {
            throw Api::notFound();
        }
        foreach ($reread as $entity) {
            try {
                $this->em->refresh($entity);
            } catch (\Doctrine\ORM\UnexpectedResultException|\Doctrine\ORM\EntityNotFoundException) {
                throw Api::notFound();
            }
        }
    }
}

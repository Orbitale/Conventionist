<?php

declare(strict_types=1);

namespace App\Domain\Venue;

use App\Entity\Enum\EventStatus;
use App\Entity\Event;
use App\Entity\EventManager;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Ce qu'un gestionnaire de lieu lit d'un évènement accueilli (SEC-21) : nom et dates s'il est
 * publié ; tout le reste seulement s'il en est lui-même gestionnaire. Un évènement brouillon ou
 * archivé qu'il ne gère pas n'est qu'« un évènement non publié ».
 */
final readonly class EventVisibility
{
    public function __construct(private EntityManagerInterface $em, private Security $security)
    {
    }

    /**
     * Vrai si le compte figure parmi les gestionnaires de l'évènement (jamais par le seul rôle de
     * super-administrateur).
     */
    public function isManagedBy(Event $event, ?User $user): bool
    {
        if (null === $user) {
            return false;
        }

        return (int) $this->em->createQuery(\sprintf('SELECT COUNT(m.id) FROM %s m WHERE m.event = :event AND m.user = :user', EventManager::class))
            ->setParameter('event', $event)->setParameter('user', $user)->getSingleScalarResult() > 0;
    }

    /**
     * Vrai si le demandeur peut lire le détail de l'évènement (gestionnaire, super-administrateur).
     */
    public function canReadDetails(Event $event): bool
    {
        return $this->security->isGranted('EVENT_READ', $event);
    }

    /**
     * Nom à citer dans une liste de blocage, ou nul si l'évènement doit seulement être compté.
     */
    public function nameFor(Event $event): ?string
    {
        return EventStatus::Published === $event->status || $this->canReadDetails($event) ? $event->name : null;
    }

    /**
     * Ajoute l'évènement à une liste de blocage, nommé ou compté.
     */
    public function block(Blockers $blockers, Event $event, string $code = 'event'): void
    {
        $name = $this->nameFor($event);
        if (null === $name) {
            $blockers->hide();

            return;
        }
        $blockers->add($code, 'event', $this->canReadDetails($event) ? $event->id->toRfc4122() : null, $name);
    }
}

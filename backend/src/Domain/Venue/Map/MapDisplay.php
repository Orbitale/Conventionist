<?php

declare(strict_types=1);

namespace App\Domain\Venue\Map;

use App\Domain\Venue\Blockers;
use App\Domain\Venue\EventVisibility;
use App\Entity\Enum\EventStatus;
use App\Entity\Event;
use App\Entity\EventMap;
use App\Entity\VenueMap;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Affichage des plans par les évènements (PLAN-11, EVT-07).
 */
final readonly class MapDisplay
{
    public function __construct(private EntityManagerInterface $em, private EventVisibility $events)
    {
    }

    /**
     * Évènements **non archivés** qui affichent le plan : ils interdisent de le dépublier ou de le
     * supprimer. Nommés si le demandeur peut les lire (publiés, ou gérés par lui), comptés sinon.
     */
    public function blockers(VenueMap $map): Blockers
    {
        /** @var list<EventMap> $rows */
        $rows = $this->em->createQueryBuilder()->select('em', 'e')->from(EventMap::class, 'em')->join('em.event', 'e')
            ->where('em.map = :map')->andWhere('e.status <> :archived')
            ->setParameter('map', $map)->setParameter('archived', EventStatus::Archived)
            ->orderBy('e.startsAt', 'ASC')->addOrderBy('e.id', 'ASC')->getQuery()->getResult();

        $blockers = new Blockers();
        foreach ($rows as $row) {
            $this->events->block($blockers, $row->event);
        }

        return $blockers;
    }

    /**
     * Retire le plan des évènements (archivés) qui l'affichaient encore, avant sa suppression.
     */
    public function detach(VenueMap $map): void
    {
        $this->em->createQuery(\sprintf('DELETE FROM %s em WHERE em.map = :map', EventMap::class))->setParameter('map', $map)->execute();
    }

    /**
     * Évènement publié portant cette adresse publique, ou nul (SEC-25).
     */
    public function publishedEvent(string $slug): ?Event
    {
        /** @var Event|null $event */
        $event = $this->em->createQueryBuilder()->select('e')->from(Event::class, 'e')
            ->where('e.slug = :slug')->andWhere('e.status = :published')
            ->setParameter('slug', $slug)->setParameter('published', EventStatus::Published)
            ->setMaxResults(1)->getQuery()->getOneOrNullResult();

        return $event;
    }

    /**
     * Plans **publiés** affichés par l'évènement, dans l'ordre choisi par ses gestionnaires.
     *
     * @return list<EventMap>
     */
    public function displayedBy(Event $event): array
    {
        /** @var list<EventMap> $rows */
        $rows = $this->em->createQueryBuilder()->select('em', 'm', 'i')->from(EventMap::class, 'em')->join('em.map', 'm')->join('m.image', 'i')
            ->where('em.event = :event')->andWhere('m.published = true')->andWhere('m.venue = :venue')
            ->setParameter('event', $event)->setParameter('venue', $event->venue)
            ->orderBy('em.position', 'ASC')->addOrderBy('em.id', 'ASC')->getQuery()->getResult();

        return $rows;
    }
}

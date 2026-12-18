<?php

declare(strict_types=1);

namespace App\State\Venue;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\Venue\HostedEvent;
use App\Domain\Venue\EventVisibility;
use App\Entity\Enum\EventStatus;
use App\Entity\Event;
use App\Entity\EventManager;
use App\Entity\Venue;
use App\Security\Session\CurrentSession;
use App\State\Common\Pages;
use App\State\Common\SubjectProvider;
use Doctrine\ORM\EntityManagerInterface;

/**
 * `listVenueHostedEvents` (LIEU-01, SEC-21) : d'un évènement qu'il ne gère pas, le gestionnaire du
 * lieu ne lit que nom et dates s'il est publié ; sinon une ligne « évènement non publié » sans
 * aucune autre donnée. L'identifiant n'est donné que pour un évènement dont le compte est lui-même
 * gestionnaire — jamais par le seul rôle de super-administrateur. Les lignes sans donnée viennent
 * après toutes les autres : leur rang ne laisse pas deviner leurs dates.
 *
 * @implements ProviderInterface<object>
 */
final readonly class HostedEventProvider implements ProviderInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private SubjectProvider $subjects,
        private EventVisibility $events,
        private CurrentSession $current,
        private Pages $pages,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        $venue = $this->subjects->provide($operation, $uriVariables, $context);
        if (!$venue instanceof Venue) {
            return null;
        }
        $user = $this->current->user();
        $qb = $this->em->createQueryBuilder()->select('e')->from(Event::class, 'e')->where('e.venue = :venue')->setParameter('venue', $venue)
            ->addSelect(\sprintf('CASE WHEN e.status = :published OR EXISTS (SELECT 1 FROM %s em WHERE em.event = e AND em.user = :access_user) THEN 0 ELSE 1 END AS HIDDEN concealed', EventManager::class))
            ->setParameter('published', EventStatus::Published)->setParameter('access_user', $user)
            ->orderBy('concealed', 'ASC')->addOrderBy('e.startsAt', 'ASC')->addOrderBy('e.id', 'ASC');

        return $this->pages->of($qb, 'COUNT(e.id)', Event::class, fn (array $events): array => array_map(function (Event $event) use ($user): HostedEvent {
            $published = EventStatus::Published === $event->status;
            $managed = $this->events->isManagedBy($event, $user);
            if (!$published && !$managed) {
                return new HostedEvent(false, false);
            }
            $zone = new \DateTimeZone($event->timezone);

            return new HostedEvent($published, $managed, $managed ? $event->id : null, $event->name, $event->startsAt->setTimezone($zone), $event->endsAt->setTimezone($zone), $event->timezone);
        }, $events), $operation, $context);
    }
}

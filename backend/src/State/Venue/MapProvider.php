<?php

declare(strict_types=1);

namespace App\State\Venue;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\Venue\MapLegendEntry;
use App\ApiResource\Venue\MapView;
use App\ApiResource\Venue\PublicMap;
use App\ApiResource\Venue\PublicMapSummary;
use App\ApiResource\Venue\PublishedMapSummary;
use App\Domain\Venue\Layout\VenueLayout;
use App\Domain\Venue\Map\MapDisplay;
use App\Domain\Venue\Map\MapNumbers;
use App\Entity\EventMap;
use App\Entity\MapElement;
use App\Entity\Venue;
use App\Entity\VenueMap;
use App\State\Common\Operations;
use App\State\Common\Pages;
use App\State\Common\SubjectProvider;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Lectures des plans, une audience par opération (SEC-05) :
 *  - gestionnaires du lieu : `listVenueMaps`, `getMap`, `listMapElements` (éditeur) ;
 *  - lecture bornée (SEC-21) : `listMapLegend`, `getMapView`, `listVenuePublishedMaps` ;
 *  - public (SEC-25) : `listPublicEventMaps`, `getPublicEventMap` — un plan n'est public que s'il
 *    est publié **et** affiché par un évènement publié ; sinon 404 pour tous, gestionnaires compris.
 *
 * @implements ProviderInterface<object>
 */
final readonly class MapProvider implements ProviderInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private SubjectProvider $subjects,
        private VenueLayout $layout,
        private MapNumbers $numbers,
        private MapDisplay $display,
        private VenueViews $views,
        private Pages $pages,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        $id = Operations::id($operation);
        if ('listPublicEventMaps' === $id || 'getPublicEventMap' === $id) {
            return $this->publicMaps($id, $uriVariables);
        }

        $subject = $this->subjects->provide($operation, $uriVariables, $context);
        switch ($id) {
            case 'listVenueMaps':
                if (!$subject instanceof Venue) {
                    return null;
                }
                $qb = $this->em->createQueryBuilder()->select('m', 'i')->from(VenueMap::class, 'm')->join('m.image', 'i')
                    ->where('m.venue = :venue')->setParameter('venue', $subject)->orderBy('m.position', 'ASC')->addOrderBy('m.id', 'ASC');

                return $this->pages->of($qb, 'COUNT(m.id)', VenueMap::class, $this->views->maps(...), $operation, $context);

            case 'listVenuePublishedMaps':
                if (!$subject instanceof Venue) {
                    return null;
                }
                /** @var list<VenueMap> $maps */
                $maps = $this->em->createQueryBuilder()->select('m', 'i')->from(VenueMap::class, 'm')->join('m.image', 'i')
                    ->where('m.venue = :venue')->andWhere('m.published = true')->setParameter('venue', $subject)
                    ->orderBy('m.position', 'ASC')->addOrderBy('m.id', 'ASC')->getQuery()->getResult();
                $counts = $this->views->elementCounts($maps);

                return array_map(static fn (VenueMap $m): PublishedMapSummary => new PublishedMapSummary($m->id, $m->name, $m->image->id, $m->image->width, $m->image->height, $counts[$m->id->toRfc4122()] ?? 0), $maps);

            case 'getMap':
                return $subject instanceof VenueMap ? $this->views->map($subject) : null;

            case 'listMapElements':
                if (!$subject instanceof VenueMap) {
                    return null;
                }
                $tree = $this->layout->tree($subject->venue);

                return array_map(static fn (MapElement $e): object => VenueViews::element($e, $tree), $this->numbers->elements($subject));

            case 'listMapLegend':
                if (!$subject instanceof VenueMap) {
                    return null;
                }
                $tree = $this->layout->tree($subject->venue);

                return array_map(static function (MapElement $e) use ($tree): MapLegendEntry {
                    $view = VenueViews::viewElement($e, $tree);

                    return new MapLegendEntry($view->number, $view->id, $view->locationId, $view->fullName, $view->type);
                }, $this->numbers->elements($subject));

            case 'getMapView':
                return $subject instanceof VenueMap ? new MapView($subject->id, $subject->name, $subject->image->id, $subject->image->width, $subject->image->height, $this->viewElements($subject)) : null;

            default:
                return $subject;
        }
    }

    /**
     * @param array<string, mixed> $uriVariables
     *
     * @return list<PublicMapSummary>|PublicMap|null
     */
    private function publicMaps(string $operationId, array $uriVariables): array|PublicMap|null
    {
        $slug = $uriVariables['slug'] ?? null;
        $event = \is_string($slug) ? $this->display->publishedEvent($slug) : null;
        if (null === $event) {
            return null;
        }
        $displayed = $this->display->displayedBy($event);

        if ('listPublicEventMaps' === $operationId) {
            $summaries = [];
            foreach ($displayed as $position => $row) {
                $summaries[] = new PublicMapSummary($row->map->id, $row->map->name, $row->map->image->id, $row->map->image->width, $row->map->image->height, $position);
            }

            return $summaries;
        }

        $mapId = Operations::uuid($uriVariables, 'mapId');
        $row = null === $mapId ? null : array_find($displayed, static fn (EventMap $r): bool => $r->map->id->equals($mapId));
        if (null === $row) {
            return null;
        }
        $map = $row->map;

        return new PublicMap($map->id, $map->name, $map->image->id, $map->image->width, $map->image->height, $event->schedulePublished, $this->viewElements($map));
    }

    /**
     * @return list<\App\ApiResource\Venue\MapViewElement>
     */
    private function viewElements(VenueMap $map): array
    {
        $tree = $this->layout->tree($map->venue);

        return array_map(static fn (MapElement $e): \App\ApiResource\Venue\MapViewElement => VenueViews::viewElement($e, $tree), $this->numbers->elements($map));
    }
}

<?php

declare(strict_types=1);

namespace App\State\Venue;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\Common\PointInput;
use App\ApiResource\Common\VersionInput;
use App\ApiResource\Venue\CreateMapElementInput;
use App\ApiResource\Venue\MapElementForManager;
use App\ApiResource\Venue\MapNumberChange;
use App\ApiResource\Venue\MapRenumbering;
use App\ApiResource\Venue\SetMapElementNumberInput;
use App\ApiResource\Venue\UpdateMapElementInput;
use App\Domain\Venue\Geometry\ShapeRules;
use App\Domain\Venue\Layout\VenueLayout;
use App\Domain\Venue\Map\MapNumbers;
use App\Entity\Enum\MapShape;
use App\Entity\MapElement;
use App\Entity\VenueMap;
use App\Security\Doctrine\Transaction;
use App\Security\Http\Violations;
use App\State\Common\Operations;
use App\State\Common\SubjectProvider;
use App\State\Common\Versions;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Éléments d'un plan (PLAN-03 à PLAN-08) : placer, modifier, numéroter, retirer, renuméroter.
 *
 * @implements ProcessorInterface<mixed, MapElementForManager|MapRenumbering|null>
 */
final readonly class MapElementProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private SubjectProvider $subjects,
        private VenueLayout $layout,
        private MapNumbers $numbers,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): MapElementForManager|MapRenumbering|null
    {
        $id = Operations::id($operation);

        if ('renumberMap' === $id) {
            \assert($data instanceof VersionInput);
            $dryRun = Operations::flag($context, 'dryRun');
            $changes = $this->numbers->renumber($this->subjects->require(VenueMap::class, $uriVariables), $dryRun, $data->version);

            return new MapRenumbering(!$dryRun, array_map(
                static fn (array $change): MapNumberChange => new MapNumberChange($change['element']->id, $change['fullName'], $change['old'], $change['new']),
                $changes,
            ));
        }

        if ('createMapElement' === $id) {
            \assert($data instanceof CreateMapElementInput);
            $map = $this->subjects->require(VenueMap::class, $uriVariables);
            // SEC-07 : l'emplacement appartient au lieu du plan ; LIEU-10 : il est actif.
            $location = $this->layout->locationOf($map->venue, $data->locationId);
            if (null === $location) {
                Violations::fail(['locationId' => 'map_element.location_not_found']);
            }
            if (!$location->active) {
                Violations::fail(['locationId' => 'map_element.location_inactive']);
            }
            $element = $this->numbers->place($map, $location, $data->shape, self::points($data->shape, $data->points));

            return VenueViews::element($element, $this->layout->tree($map->venue));
        }

        $element = $this->subjects->require(MapElement::class, $uriVariables);
        switch ($id) {
            case 'updateMapElement':
                \assert($data instanceof UpdateMapElementInput);
                $points = self::points($element->shape, $data->points);
                Versions::guarded($this->em, $element, $data->version, static function () use ($element, $points, $data): void {
                    $element->points = $points;
                    $element->labelHidden = $data->labelHidden;
                });
                break;

            case 'setMapElementNumber':
                \assert($data instanceof SetMapElementNumberInput);
                $this->numbers->assign($element, $data->number, $data->swap, $data->version);
                break;

            case 'removeMapElement':
                Transaction::run($this->em, function () use ($element): void {
                    $this->em->remove($element);
                });

                return null;

            default:
                throw new \LogicException(\sprintf('Opération inattendue : %s', $id));
        }

        return VenueViews::element($element, $this->layout->tree($element->map->venue));
    }

    /**
     * Points reçus, validés pour la forme (PLAN-03) : 422 sur le champ `points` sinon.
     *
     * @param array<array-key, mixed> $input
     *
     * @return list<array{x: float, y: float}>
     */
    private static function points(MapShape $shape, array $input): array
    {
        $points = [];
        foreach ($input as $point) {
            if ($point instanceof PointInput) {
                $points[] = ['x' => $point->x, 'y' => $point->y];
            } elseif (\is_array($point) && is_numeric($point['x'] ?? null) && is_numeric($point['y'] ?? null)) {
                $points[] = ['x' => (float) $point['x'], 'y' => (float) $point['y']];
            } else {
                Violations::fail(['points' => ShapeRules::OUT_OF_BOUNDS]);
            }
        }
        $violation = ShapeRules::violation($shape, $points);
        if (null !== $violation) {
            Violations::fail(['points' => $violation]);
        }

        return $points;
    }
}

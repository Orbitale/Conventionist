<?php

declare(strict_types=1);

namespace App\Tests\Concurrency\Task;

use ApiPlatform\Metadata\Delete;
use ApiPlatform\OpenApi\Model\Operation;
use App\Domain\Venue\Map\MapNumbers;
use App\Entity\Enum\MapShape;
use App\Entity\Location;
use App\Entity\MapElement;
use App\Entity\VenueMap;
use App\State\Venue\LocationProcessor;
use App\Tests\Concurrency\ConcurrentTask;
use App\Tests\Security\Tooling\Services;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Container\ContainerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Une écriture de numéro sur un plan (SEC-14), selon `action` :
 *  - `place`    : placer l'emplacement `location` sur le plan `map` (plus petit numéro libre) ;
 *  - `assign`   : donner le numéro `number` à l'élément `element` (`swap` : échange si pris) ;
 *  - `renumber` : renuméroter tout le plan `map` ;
 *  - `delete-location` : supprimer l'emplacement `location` (LIEU-06), comme `deleteLocation`.
 */
final class MapNumberTask implements ConcurrentTask
{
    public function run(ContainerInterface $container, array $arguments): array
    {
        $em = Services::get($container, EntityManagerInterface::class);
        $numbers = Services::get($container, MapNumbers::class);

        switch ($arguments['action']) {
            case 'place':
                $map = $em->find(VenueMap::class, Uuid::fromString((string) $arguments['map']));
                $location = $em->find(Location::class, Uuid::fromString((string) $arguments['location']));
                \assert(null !== $map && null !== $location);
                $element = $numbers->place($map, $location, MapShape::Marker, [['x' => (float) $arguments['x'], 'y' => (float) $arguments['y']]]);

                return ['number' => $element->number];

            case 'delete-location':
                $operation = new Delete(openapi: new Operation(operationId: 'deleteLocation'));
                Services::get($container, LocationProcessor::class)->process(null, $operation, ['id' => (string) $arguments['location']]);

                return ['deleted' => true];

            case 'assign':
                $element = $em->find(MapElement::class, Uuid::fromString((string) $arguments['element']));
                \assert(null !== $element);
                $numbers->assign($element, (int) $arguments['number'], (bool) $arguments['swap'], $element->version);

                return ['number' => (int) $arguments['number']];

            case 'renumber':
                $map = $em->find(VenueMap::class, Uuid::fromString((string) $arguments['map']));
                \assert(null !== $map);

                return ['changes' => \count($numbers->renumber($map, false))];

            default:
                throw new \InvalidArgumentException('Action inconnue.');
        }
    }
}

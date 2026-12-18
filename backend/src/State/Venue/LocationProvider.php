<?php

declare(strict_types=1);

namespace App\State\Venue;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Domain\Venue\Layout\VenueLayout;
use App\Entity\Venue;
use App\State\Common\Operations;
use App\State\Common\SubjectProvider;

/**
 * `listVenueLocations` (LIEU-04, SEC-21) : arbre des emplacements en liste à plat, dans l'ordre
 * d'agencement (chaque étage, ses salles, leurs stands), emplacements désactivés compris.
 *
 * @implements ProviderInterface<object>
 */
final readonly class LocationProvider implements ProviderInterface
{
    public function __construct(private SubjectProvider $subjects, private VenueLayout $layout, private VenueViews $views)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        $subject = $this->subjects->provide($operation, $uriVariables, $context);
        if ('listVenueLocations' !== Operations::id($operation)) {
            return $subject;
        }

        return $subject instanceof Venue ? $this->views->locations($this->layout->tree($subject)) : null;
    }
}

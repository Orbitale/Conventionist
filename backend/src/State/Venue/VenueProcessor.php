<?php

declare(strict_types=1);

namespace App\State\Venue;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\Common\DuplicateInput;
use App\ApiResource\Venue\CreateVenueInput;
use App\ApiResource\Venue\UpdateVenueInput;
use App\ApiResource\Venue\VenueForManager;
use App\Domain\Venue\VenueLifecycle;
use App\Entity\Venue;
use App\Security\Session\CurrentSession;
use App\State\Common\Operations;
use App\State\Common\SubjectProvider;
use App\State\Common\Versions;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Écritures d'un lieu : création (LIEU-02), informations (LIEU-03), duplication (LIEU-08),
 * suppression (LIEU-09).
 *
 * @implements ProcessorInterface<mixed, VenueForManager|null>
 */
final readonly class VenueProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private VenueLifecycle $lifecycle,
        private VenueViews $views,
        private SubjectProvider $subjects,
        private CurrentSession $current,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ?VenueForManager
    {
        $user = $this->current->requireUser();
        $id = Operations::id($operation);

        if ('createVenue' === $id) {
            \assert($data instanceof CreateVenueInput);

            return $this->views->venue($this->lifecycle->create(trim($data->name), trim($data->address), self::text($data->city), $user));
        }

        $venue = $this->subjects->require(Venue::class, $uriVariables);
        switch ($id) {
            case 'updateVenue':
                \assert($data instanceof UpdateVenueInput);
                Versions::guarded($this->em, $venue, $data->version, static function () use ($venue, $data): void {
                    $venue->name = trim($data->name);
                    $venue->address = trim($data->address);
                    $venue->city = self::text($data->city);
                    $venue->contactDetails = self::text($data->contactDetails);
                    $venue->accessInfo = self::text($data->accessInfo);
                    $venue->accessibilityInfo = self::text($data->accessibilityInfo);
                });

                return $this->views->venue($venue);

            case 'duplicateVenue':
                \assert($data instanceof DuplicateInput);

                return $this->views->venue($this->lifecycle->duplicate($venue, trim($data->name), $user));

            case 'deleteVenue':
                $this->lifecycle->delete($venue, $user);

                return null;

            default:
                throw new \LogicException(\sprintf('Opération inattendue : %s', $id));
        }
    }

    /**
     * Texte facultatif : vide = absent.
     */
    public static function text(?string $value): ?string
    {
        $value = null === $value ? '' : trim($value);

        return '' === $value ? null : $value;
    }
}

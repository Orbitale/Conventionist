<?php

declare(strict_types=1);

namespace App\State\Venue;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Domain\Venue\Membership\VenueMembers;
use App\Entity\VenueAuthorizedOrganizer;
use App\Entity\VenueManager;
use App\Security\Session\CurrentSession;
use App\State\Common\Operations;
use App\State\Common\SubjectProvider;

/**
 * Retrait d'un gestionnaire (ROL-04 : dernier gestionnaire, ancienneté) ou d'un organisateur
 * autorisé (LIEU-11 : sans effet sur les évènements déjà créés).
 *
 * @implements ProcessorInterface<mixed, null>
 */
final readonly class VenueMemberProcessor implements ProcessorInterface
{
    public function __construct(private VenueMembers $members, private SubjectProvider $subjects, private CurrentSession $current)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        $user = $this->current->requireUser();
        if ('removeVenueManager' === Operations::id($operation)) {
            // SEC-24 : l'authentification récente est exigée par la règle d'accès de l'opération.
            $this->members->removeManager($this->subjects->require(VenueManager::class, $uriVariables), $user);
        } else {
            $this->members->removeOrganizer($this->subjects->require(VenueAuthorizedOrganizer::class, $uriVariables), $user);
        }

        return null;
    }
}

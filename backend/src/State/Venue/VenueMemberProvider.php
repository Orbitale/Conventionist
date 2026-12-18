<?php

declare(strict_types=1);

namespace App\State\Venue;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\Venue\VenueMember;
use App\ApiResource\Venue\VenueOrganizer;
use App\Entity\Venue;
use App\Entity\VenueAuthorizedOrganizer;
use App\Entity\VenueManager;
use App\State\Common\Operations;
use App\State\Common\Pages;
use App\State\Common\SubjectProvider;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Gestionnaires et organisateurs autorisés d'un lieu (LIEU-07, LIEU-11), du plus ancien au plus
 * récent. Audience GL : l'e-mail est visible (annexe B). Un compte supprimé n'apparaît plus : ses
 * rôles sont retirés à la suppression.
 *
 * @implements ProviderInterface<object>
 */
final readonly class VenueMemberProvider implements ProviderInterface
{
    public function __construct(private EntityManagerInterface $em, private SubjectProvider $subjects, private Pages $pages)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        $id = Operations::id($operation);
        $subject = $this->subjects->provide($operation, $uriVariables, $context);
        if (!\in_array($id, ['listVenueManagers', 'listVenueAuthorizedOrganizers'], true)) {
            return $subject;
        }
        if (!$subject instanceof Venue) {
            return null;
        }

        $managers = 'listVenueManagers' === $id;
        $qb = $this->em->createQueryBuilder()->select('m', 'u')->from($managers ? VenueManager::class : VenueAuthorizedOrganizer::class, 'm')->join('m.user', 'u')
            ->where('m.venue = :venue')->setParameter('venue', $subject)->orderBy('m.addedAt', 'ASC')->addOrderBy('m.id', 'ASC');

        return $this->pages->of($qb, 'COUNT(m.id)', $managers ? VenueManager::class : VenueAuthorizedOrganizer::class, static fn (array $rows): array => array_map(
            static fn (VenueManager|VenueAuthorizedOrganizer $row): VenueMember|VenueOrganizer => $row instanceof VenueManager
                ? new VenueMember($row->id, $row->user->getId(), $row->user->getDisplayName(), $row->user->getEmail(), $row->addedAt)
                : new VenueOrganizer($row->id, $row->user->getId(), $row->user->getDisplayName(), $row->user->getEmail(), $row->addedAt),
            $rows,
        ), $operation, $context);
    }
}

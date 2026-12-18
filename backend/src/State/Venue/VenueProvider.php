<?php

declare(strict_types=1);

namespace App\State\Venue;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Entity\User;
use App\Entity\Venue;
use App\Entity\VenueAuthorizedOrganizer;
use App\Entity\VenueManager;
use App\Security\Http\ApiProblemException;
use App\Security\Session\CurrentSession;
use App\Security\Voter\SuperAdminOverride;
use App\State\Common\Operations;
use App\State\Common\Pages;
use App\State\Common\SubjectProvider;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/**
 * Lectures d'un lieu : « mes lieux », lieu complet (GL), lieux où créer un évènement, lecture bornée
 * (SEC-21). Les collections sont filtrées à la source sur le compte (SEC-03).
 *
 * @implements ProviderInterface<object>
 */
final readonly class VenueProvider implements ProviderInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private VenueViews $views,
        private Pages $pages,
        private CurrentSession $current,
        private SuperAdminOverride $superAdmin,
        private SubjectProvider $subjects,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        switch (Operations::id($operation)) {
            case 'listMyVenues':
                $user = $this->current->requireUser();
                $qb = $this->em->createQueryBuilder()->select('v')->from(Venue::class, 'v')->orderBy('v.name', 'ASC')->addOrderBy('v.id', 'ASC');
                $all = Operations::flag($context, 'all');
                if ($all) {
                    // INST-06 : supervision de tous les lieux, réservée au super-administrateur (second facteur actif).
                    if (!$this->superAdmin->applies($user)) {
                        throw ApiProblemException::forbidden('super_admin_required', 'Réservé aux super-administrateurs.');
                    }
                } else {
                    self::restrict($qb, $user, false);
                }

                return $this->pages->of($qb, 'COUNT(v.id)', Venue::class, fn (array $venues): array => $this->views->venues($venues, $all ? $this->activeManagers($venues) : null), $operation, $context);

            case 'listOrganizableVenues':
                $user = $this->current->requireUser();
                $qb = $this->em->createQueryBuilder()->select('v')->from(Venue::class, 'v')->orderBy('v.name', 'ASC')->addOrderBy('v.id', 'ASC');
                // ROL-03 : un super-administrateur rattache un évènement à n'importe quel lieu.
                if (!$this->superAdmin->applies($user)) {
                    self::restrict($qb, $user, true);
                }

                return $this->pages->of($qb, 'COUNT(v.id)', Venue::class, static fn (array $venues): array => array_map(VenueViews::overview(...), $venues), $operation, $context);

            case 'getVenue':
                $venue = $this->subjects->provide($operation, $uriVariables, $context);

                return $venue instanceof Venue ? $this->views->venue($venue) : null;

            case 'getVenueOverview':
                $venue = $this->subjects->provide($operation, $uriVariables, $context);

                return $venue instanceof Venue ? VenueViews::overview($venue) : null;

            default:
                return $this->subjects->provide($operation, $uriVariables, $context);
        }
    }

    /**
     * @param list<Venue> $venues
     *
     * @return array<string, int> gestionnaires au compte actif, par lieu ; absent : objet orphelin
     */
    private function activeManagers(array $venues): array
    {
        $counts = [];
        foreach ($this->em->getRepository(VenueManager::class)->findBy(['venue' => $venues]) as $manager) {
            if ($manager->user->isActive()) {
                $id = $manager->venue->id->toRfc4122();
                $counts[$id] = ($counts[$id] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * Lieux dont le compte est gestionnaire (et, si `$withOrganizer`, organisateur autorisé).
     */
    private static function restrict(QueryBuilder $qb, User $user, bool $withOrganizer): void
    {
        $condition = \sprintf('EXISTS (SELECT 1 FROM %s vm WHERE vm.venue = v AND vm.user = :access_user)', VenueManager::class);
        if ($withOrganizer) {
            $condition .= \sprintf(' OR EXISTS (SELECT 1 FROM %s vo WHERE vo.venue = v AND vo.user = :access_user)', VenueAuthorizedOrganizer::class);
        }
        $qb->andWhere($condition)->setParameter('access_user', $user);
    }
}

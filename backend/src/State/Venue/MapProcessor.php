<?php

declare(strict_types=1);

namespace App\State\Venue;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\Common\DuplicateInput;
use App\ApiResource\Common\MovePositionInput;
use App\ApiResource\Common\VersionInput;
use App\ApiResource\Venue\CreateMapInput;
use App\ApiResource\Venue\MapForManager;
use App\ApiResource\Venue\UpdateMapInput;
use App\Domain\File\StoredFiles;
use App\Domain\Venue\Audit\VenueAudit;
use App\Domain\Venue\Layout\VenueLayout;
use App\Domain\Venue\Map\MapDisplay;
use App\Domain\Venue\VenueLifecycle;
use App\Entity\Enum\StoredFilePurpose;
use App\Entity\Location;
use App\Entity\StoredFile;
use App\Entity\Venue;
use App\Entity\VenueMap;
use App\Security\Doctrine\Transaction;
use App\Security\Http\Violations;
use App\Security\Session\CurrentSession;
use App\State\Common\Operations;
use App\State\Common\SubjectProvider;
use App\State\Common\Versions;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Plans d'un lieu (PLAN-01, PLAN-02, PLAN-11, PLAN-13) : créer, renommer, changer l'image ou le
 * sujet, réordonner, dupliquer, publier, dépublier, supprimer.
 *
 * @implements ProcessorInterface<mixed, MapForManager|null>
 */
final readonly class MapProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private SubjectProvider $subjects,
        private VenueLayout $layout,
        private VenueLifecycle $lifecycle,
        private MapDisplay $display,
        private StoredFiles $files,
        private VenueAudit $audit,
        private VenueViews $views,
        private CurrentSession $current,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ?MapForManager
    {
        $user = $this->current->requireUser();
        $id = Operations::id($operation);

        if ('createMap' === $id) {
            \assert($data instanceof CreateMapInput);
            $venue = $this->subjects->require(Venue::class, $uriVariables);
            $subject = $this->subjectOf($venue, $data->subjectLocationId);

            return $this->views->map(Transaction::run($this->em, function () use ($venue, $data, $subject): VenueMap {
                $this->lock($venue);
                $image = $this->imageOf($venue, $data->imageId);
                $map = new VenueMap($venue, trim($data->name), $image);
                $map->subject = $subject;
                $map->position = \count($this->mapsOf($venue));
                $this->em->persist($map);

                return $map;
            }));
        }

        $map = $this->subjects->require(VenueMap::class, $uriVariables);
        $venue = $map->venue;
        switch ($id) {
            case 'updateMap':
                \assert($data instanceof UpdateMapInput);
                $subject = $this->subjectOf($venue, $data->subjectLocationId);
                $previous = $map->image;
                $obsolete = Versions::guarded($this->em, $map, $data->version, function () use ($map, $venue, $data, $subject, $previous): ?string {
                    // Verrou du lieu : une image remplacée ne disparaît pas pendant qu'un autre plan la prend.
                    $this->lock($venue);
                    $image = $data->imageId->equals($previous->id) ? $previous : $this->imageOf($venue, $data->imageId);
                    $map->name = trim($data->name);
                    $map->image = $image;
                    $map->subject = $subject;

                    // PLAN-13 : les éléments restent (coordonnées relatives) ; l'ancienne image disparaît si plus rien ne l'utilise.
                    return $previous === $image ? null : $this->files->removeIfUnreferenced($previous, [$map]);
                });
                $this->forget($obsolete);
                break;

            case 'moveMap':
                \assert($data instanceof MovePositionInput);
                Transaction::run($this->em, function () use ($map, $venue, $data): void {
                    $this->lock($venue);
                    $others = array_values(array_filter($this->mapsOf($venue), static fn (VenueMap $m): bool => !$m->id->equals($map->id)));
                    $position = min($data->position, \count($others));
                    Versions::bump($this->em->getConnection(), 'venue_map', $map, $data->version, ['position' => $position]);
                    array_splice($others, $position, 0, [$map]);
                    foreach ($others as $index => $other) {
                        if (!$other->id->equals($map->id) && $other->position !== $index) {
                            $this->em->getConnection()->update('venue_map', ['position' => $index], ['id' => $other->id->toRfc4122()]);
                        }
                    }
                });
                $this->em->refresh($map);
                break;

            case 'duplicateMap':
                \assert($data instanceof DuplicateInput);
                $copy = $this->lifecycle->copying(function (\ArrayObject $written) use ($map, $venue, $data, $user): VenueMap {
                    $this->lock($venue);

                    return $this->lifecycle->copyMap($map, $venue, trim($data->name), \count($this->mapsOf($venue)), $user, null, $written);
                });
                $this->audit->log('venue.map.duplicated', $venue, $map, ['copyId' => $copy->id->toRfc4122(), 'name' => $copy->name], $user);

                return $this->views->map($copy);

            case 'publishMap':
            case 'unpublishMap':
                \assert($data instanceof VersionInput);
                $publish = 'publishMap' === $id;
                $changed = $map->published !== $publish;
                Versions::guarded($this->em, $map, $data->version, function () use ($map, $publish): void {
                    if (!$publish) {
                        $this->refuseWhileDisplayed($map);
                    }
                    $map->published = $publish;
                });
                if ($changed) {
                    $this->audit->log($publish ? 'venue.map.published' : 'venue.map.unpublished', $venue, $map, ['name' => $map->name], $user);
                }
                break;

            case 'deleteMap':
                $name = $map->name;
                $image = $map->image;
                $obsolete = Transaction::run($this->em, function () use ($map, $venue, $image): ?string {
                    $this->lock($venue);
                    $this->refuseWhileDisplayed($map);
                    $this->display->detach($map);
                    $this->em->remove($map);
                    $this->em->flush();
                    $others = $this->mapsOf($venue);
                    foreach ($others as $index => $other) {
                        if ($other->position !== $index) {
                            $this->em->getConnection()->update('venue_map', ['position' => $index], ['id' => $other->id->toRfc4122()]);
                        }
                    }

                    return $this->files->removeIfUnreferenced($image);
                });
                $this->forget($obsolete);
                $this->audit->log('venue.map.deleted', $venue, null, ['name' => $name], $user);

                return null;

            default:
                throw new \LogicException(\sprintf('Opération inattendue : %s', $id));
        }

        return $this->views->map($map);
    }

    /**
     * Image envoyée pour **ce** lieu (SEC-07) : un identifiant d'un autre lieu, d'un évènement ou
     * inconnu reçoit la même réponse.
     */
    private function imageOf(Venue $venue, Uuid $id): StoredFile
    {
        $file = $this->em->find(StoredFile::class, $id);
        if (null === $file || StoredFilePurpose::MapBackground !== $file->purpose || null === $file->venue || !$file->venue->id->equals($venue->id)) {
            Violations::fail(['imageId' => 'map.image_not_found']);
        }

        return $file;
    }

    private function subjectOf(Venue $venue, ?Uuid $id): ?Location
    {
        if (null === $id) {
            return null;
        }

        return $this->layout->locationOf($venue, $id) ?? Violations::fail(['subjectLocationId' => 'map.subject_not_found']);
    }

    /**
     * @return list<VenueMap> plans du lieu, dans l'ordre
     */
    private function mapsOf(Venue $venue): array
    {
        /** @var list<VenueMap> $maps */
        $maps = $this->em->createQueryBuilder()->select('m')->from(VenueMap::class, 'm')->where('m.venue = :venue')->setParameter('venue', $venue)
            ->orderBy('m.position', 'ASC')->addOrderBy('m.id', 'ASC')->getQuery()->getResult();

        return $maps;
    }

    /**
     * PLAN-11 : refuse de dépublier ou de supprimer un plan affiché par un évènement non archivé. À
     * appeler en transaction : le verrou de ligne du plan empêche un évènement de se mettre à
     * l'afficher entre le contrôle et l'écriture (sa clé étrangère attend le verrou).
     */
    private function refuseWhileDisplayed(VenueMap $map): void
    {
        $this->em->getConnection()->executeQuery('SELECT id FROM venue_map WHERE id = :id FOR UPDATE', ['id' => $map->id->toRfc4122()]);
        $blockers = $this->display->blockers($map);
        if (!$blockers->isEmpty()) {
            throw $blockers->conflict('has_dependents', 'Ce plan est affiché par un évènement.');
        }
    }

    private function forget(?string $storageName): void
    {
        if (null !== $storageName) {
            $this->files->deleteContents($storageName);
        }
    }

    private function lock(Venue $venue): void
    {
        $this->em->getConnection()->executeQuery('SELECT id FROM venue WHERE id = :id FOR UPDATE', ['id' => $venue->id->toRfc4122()]);
    }
}

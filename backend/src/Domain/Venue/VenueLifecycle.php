<?php

declare(strict_types=1);

namespace App\Domain\Venue;

use App\Account\Invitation\InvitationManager;
use App\Domain\File\StoredFiles;
use App\Domain\Venue\Audit\VenueAudit;
use App\Domain\Venue\Invitation\AuthorizedOrganizerInvitationType;
use App\Domain\Venue\Invitation\VenueManagerInvitationType;
use App\Domain\Venue\Layout\VenueLayout;
use App\Domain\Venue\Map\MapNumbers;
use App\Entity\Event;
use App\Entity\Location;
use App\Entity\LocationEquipment;
use App\Entity\MapElement;
use App\Entity\StoredFile;
use App\Entity\User;
use App\Entity\Venue;
use App\Entity\VenueAuthorizedOrganizer;
use App\Entity\VenueManager;
use App\Entity\VenueMap;
use App\Security\Doctrine\Transaction;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Création, duplication et suppression d'un lieu (LIEU-02, LIEU-08, LIEU-09).
 */
final readonly class VenueLifecycle
{
    public function __construct(
        private EntityManagerInterface $em,
        private VenueLayout $layout,
        private MapNumbers $numbers,
        private StoredFiles $files,
        private EventVisibility $events,
        private InvitationManager $invitations,
        private VenueAudit $audit,
        private ClockInterface $clock,
    ) {
    }

    /**
     * ROL-02 : l'auteur devient le premier gestionnaire.
     */
    public function create(string $name, string $address, ?string $city, User $author): Venue
    {
        return Transaction::run($this->em, function () use ($name, $address, $city, $author): Venue {
            $venue = new Venue($name, $address, $this->clock->now());
            $venue->city = $city;
            $this->em->persist($venue);
            $this->em->persist(new VenueManager($venue, $author, $this->clock->now()));
            $this->audit->log('venue.created', $venue, null, ['name' => $name], $author);

            return $venue;
        });
    }

    /**
     * LIEU-08 : copie les informations, l'agencement (réglages et matériel compris) et les plans
     * (éléments et numéros compris ; chaque image est **copiée**, SEC-10). Ne copie ni les
     * évènements, ni les gestionnaires, ni les organisateurs autorisés : l'auteur est le seul
     * gestionnaire de la copie. Les plans de la copie sont des **brouillons**.
     */
    public function duplicate(Venue $source, string $name, User $author): Venue
    {
        return $this->copying(function (\ArrayObject $written) use ($source, $name, $author): Venue {
            $now = $this->clock->now();
            $copy = new Venue($name, $source->address, $now);
            $copy->city = $source->city;
            $copy->contactDetails = $source->contactDetails;
            $copy->accessInfo = $source->accessInfo;
            $copy->accessibilityInfo = $source->accessibilityInfo;
            $this->em->persist($copy);
            $this->em->persist(new VenueManager($copy, $author, $now));
            // Le lieu existe en base avant ses fichiers (clé étrangère et verrou du quota).
            $this->em->flush();

            $tree = $this->layout->tree($source);
            $equipment = $this->layout->equipmentOf($tree->ordered());
            /** @var array<string, Location> $locations copie de chaque emplacement, par identifiant d'origine */
            $locations = [];
            foreach ($tree->ordered() as $original) {
                $location = new Location($copy, $original->type, $original->name);
                $location->parent = null === $original->parent ? null : $locations[$original->parent->id->toRfc4122()];
                $location->position = $original->position;
                $location->capacity = $original->capacity;
                $location->accessibilityNotes = $original->accessibilityNotes;
                $location->active = $original->active;
                $this->em->persist($location);
                $locations[$original->id->toRfc4122()] = $location;
                foreach ($equipment[$original->id->toRfc4122()] ?? [] as $item) {
                    $copied = new LocationEquipment($location, $item->name);
                    $copied->quantity = $item->quantity;
                    $this->em->persist($copied);
                }
            }

            /** @var list<VenueMap> $maps */
            $maps = $this->em->createQueryBuilder()->select('m')->from(VenueMap::class, 'm')->where('m.venue = :venue')->setParameter('venue', $source)
                ->orderBy('m.position', 'ASC')->addOrderBy('m.id', 'ASC')->getQuery()->getResult();
            foreach ($maps as $original) {
                $this->copyMap($original, $copy, $original->name, $original->position, $author, $locations, $written);
            }

            $this->audit->log('venue.duplicated', $source, null, ['copyId' => $copy->id->toRfc4122(), 'copyName' => $name], $author);
            $this->audit->log('venue.created', $copy, null, ['name' => $name, 'duplicatedFrom' => $source->id->toRfc4122()], $author);

            return $copy;
        });
    }

    /**
     * Copie d'un plan (PLAN-01) : brouillon, image copiée, éléments et numéros conservés. À appeler
     * dans `copying()`.
     *
     * @param array<string, Location>|null $locations correspondance des emplacements vers un autre lieu (duplication de lieu) ; nul : même lieu
     * @param \ArrayObject<int, string>    $written   noms de stockage des fichiers écrits, complétés ici
     */
    public function copyMap(VenueMap $source, Venue $venue, string $name, int $position, User $author, ?array $locations, \ArrayObject $written): VenueMap
    {
        $image = $this->files->copy($source->image, venue: $venue, uploadedBy: $author);
        $written[] = $image->storageName;
        $map = new VenueMap($venue, $name, $image);
        $map->position = $position;
        $map->published = false;
        $map->subject = null === $source->subject ? null : (null === $locations ? $source->subject : ($locations[$source->subject->id->toRfc4122()] ?? null));
        $this->em->persist($map);

        foreach ($this->numbers->elements($source) as $element) {
            $location = null === $locations ? $element->location : ($locations[$element->location->id->toRfc4122()] ?? null);
            if (null === $location) {
                continue;
            }
            $copied = new MapElement($map, $location, $element->shape, MapNumbers::points($element));
            $copied->number = $element->number;
            $copied->labelHidden = $element->labelHidden;
            $this->em->persist($copied);
        }

        return $map;
    }

    /**
     * Transaction d'une duplication : si elle échoue (quota, erreur), les fichiers déjà copiés sur
     * le disque sont effacés — la base, elle, est annulée.
     *
     * @template T
     *
     * @param callable(\ArrayObject<int, string>): T $work reçoit la liste des fichiers écrits, à compléter
     *
     * @return T
     */
    public function copying(callable $work): mixed
    {
        /** @var \ArrayObject<int, string> $written */
        $written = new \ArrayObject();
        try {
            return Transaction::run($this->em, static fn (): mixed => $work($written));
        } catch (\Throwable $error) {
            foreach ($written as $storageName) {
                $this->files->deleteContents($storageName);
            }
            if ($this->em->isOpen()) {
                // Refus métier (quota) : la copie à moitié construite ne doit jamais être écrite plus tard.
                $this->em->clear();
            }
            throw $error;
        }
    }

    /**
     * Évènements accueillis qui interdisent la suppression (LIEU-09) : tous, quel que soit leur
     * état. Nommés si le demandeur peut les lire, comptés sinon (SEC-21).
     */
    public function deletionBlockers(Venue $venue): Blockers
    {
        /** @var list<Event> $events */
        $events = $this->em->createQueryBuilder()->select('e')->from(Event::class, 'e')->where('e.venue = :venue')->setParameter('venue', $venue)
            ->orderBy('e.startsAt', 'ASC')->addOrderBy('e.id', 'ASC')->getQuery()->getResult();
        $blockers = new Blockers();
        foreach ($events as $event) {
            $this->events->block($blockers, $event);
        }

        return $blockers;
    }

    /**
     * Supprime un lieu sans évènement, avec son agencement, ses plans, ses fichiers, ses rôles et
     * ses invitations en attente.
     */
    public function delete(Venue $venue, ?User $actor): void
    {
        $name = $venue->name;

        $files = Transaction::run($this->em, function () use ($venue): array {
            // Sous verrou du lieu : ni évènement ni fichier ne peut s'y rattacher entre le contrôle et la suppression.
            $this->em->getConnection()->executeQuery('SELECT id FROM venue WHERE id = :id FOR UPDATE', ['id' => $venue->id->toRfc4122()]);
            $blockers = $this->deletionBlockers($venue);
            if (!$blockers->isEmpty()) {
                throw $blockers->conflict('has_dependents', 'Ce lieu accueille des évènements.');
            }
            /** @var list<StoredFile> $files */
            $files = $this->em->getRepository(StoredFile::class)->findBy(['venue' => $venue]);

            $this->invitations->revokeAllForTarget(VenueManagerInvitationType::CODE, $venue);
            $this->invitations->revokeAllForTarget(AuthorizedOrganizerInvitationType::CODE, $venue);

            $delete = fn (string $dql): mixed => $this->em->createQuery($dql)->setParameter('venue', $venue)->execute();
            $delete(\sprintf('DELETE FROM %s e WHERE e.map IN (SELECT m.id FROM %s m WHERE m.venue = :venue)', MapElement::class, VenueMap::class));
            $delete(\sprintf('DELETE FROM %s m WHERE m.venue = :venue', VenueMap::class));
            $delete(\sprintf('DELETE FROM %s q WHERE q.location IN (SELECT l.id FROM %s l WHERE l.venue = :venue)', LocationEquipment::class, Location::class));
            $delete(\sprintf('DELETE FROM %s f WHERE f.venue = :venue', StoredFile::class));
            $delete(\sprintf('DELETE FROM %s x WHERE x.venue = :venue', VenueManager::class));
            $delete(\sprintf('DELETE FROM %s x WHERE x.venue = :venue', VenueAuthorizedOrganizer::class));
            // L'arbre des emplacements part avec le lieu (suppression en cascade de la base, en une instruction).
            $this->em->getConnection()->executeStatement('DELETE FROM venue WHERE id = :id', ['id' => $venue->id->toRfc4122()]);

            return $files;
        });
        $this->em->clear();

        foreach ($files as $file) {
            $this->files->deleteContents($file->storageName);
        }
        $this->audit->log('venue.deleted', $venue, null, ['name' => $name], $actor);
    }
}

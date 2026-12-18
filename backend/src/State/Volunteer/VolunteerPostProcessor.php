<?php

declare(strict_types=1);

namespace App\State\Volunteer;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\Common\MovePositionInput;
use App\ApiResource\Volunteer\UpdateVolunteerPostInput;
use App\ApiResource\Volunteer\VolunteerPostInput;
use App\ApiResource\Volunteer\VolunteerPostView;
use App\Domain\Venue\Blockers;
use App\Entity\Enum\WishStatus;
use App\Entity\Event;
use App\Entity\Location;
use App\Entity\ShiftWish;
use App\Entity\VolunteerPost;
use App\Entity\VolunteerShift;
use App\Entity\VolunteerTeam;
use App\Security\Http\Violations;
use App\State\Common\SubjectProvider;
use App\State\Common\Versions;
use App\State\Event\Api;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Postes (BENO-01, BENO-R1, BENO-R4). Le droit d'un responsable sur l'équipe visée a été vérifié
 * par le provider, avant la validation.
 *
 * @implements ProcessorInterface<mixed, VolunteerPostView|null>
 */
final readonly class VolunteerPostProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private SubjectProvider $subjects,
        private VolunteerView $view,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ?VolunteerPostView
    {
        switch (Api::operationId($operation)) {
            case 'createVolunteerPost':
                \assert($data instanceof VolunteerPostInput);
                $post = $this->create($this->subjects->require(Event::class, $uriVariables), $data);
                break;
            case 'updateVolunteerPost':
                \assert($data instanceof UpdateVolunteerPostInput);
                $post = $this->subjects->require(VolunteerPost::class, $uriVariables);
                Versions::guarded($this->em, $post, $data->version, function () use ($post, $data): void {
                    $post->name = trim($data->name);
                    $this->fill($post, $data);
                });
                break;
            case 'moveVolunteerPost':
                \assert($data instanceof MovePositionInput);
                $post = $this->subjects->require(VolunteerPost::class, $uriVariables);
                $this->move($post, $data);
                break;
            case 'deleteVolunteerPost':
                $this->delete($this->subjects->require(VolunteerPost::class, $uriVariables));

                return null;
            default:
                throw new \LogicException('Opération inattendue.');
        }

        return $this->view->posts([$post])[0];
    }

    private function create(Event $event, VolunteerPostInput $input): VolunteerPost
    {
        return Api::transaction($this->em, function () use ($event, $input): VolunteerPost {
            $post = new VolunteerPost($event, trim($input->name));
            $this->fill($post, $input);
            $post->position = \count($this->siblings($post));
            $this->em->persist($post);

            return $post;
        });
    }

    private function fill(VolunteerPost $post, VolunteerPostInput|UpdateVolunteerPostInput $input): void
    {
        $team = null === $input->teamId ? null : $this->em->find(VolunteerTeam::class, $input->teamId);
        if (null !== $input->teamId && $team?->event !== $post->event) {
            Violations::fail(['teamId' => 'team.unknown']);
        }
        $location = null === $input->locationId ? null : $this->em->find(Location::class, $input->locationId);
        if (null !== $input->locationId) {
            if (null === $location || $location->venue !== $post->event->venue) {
                Violations::fail(['locationId' => 'location.unknown']);
            }
            // Un emplacement désactivé depuis reste en place ; il ne se choisit plus.
            if (!$location->active && $location !== $post->location) {
                Violations::fail(['locationId' => 'location.inactive']);
            }
        }
        $freeLocation = VolunteerApplications::text($input->freeLocation);
        if (null !== $location && null !== $freeLocation) {
            Violations::fail(['freeLocation' => 'location.exclusive']);
        }
        $post->team = $team;
        $post->location = $location;
        $post->freeLocation = $freeLocation;
        $post->publicDescription = VolunteerApplications::text($input->publicDescription);
        $post->instructions = VolunteerApplications::text($input->instructions);
        $post->desiredSkills = VolunteerApplications::text($input->desiredSkills);
        $post->public = $input->public;
    }

    /**
     * Rang parmi les postes de la même équipe (ou sans équipe). Seul le poste déplacé change de
     * version : réordonner ne périme pas l'édition des autres.
     */
    private function move(VolunteerPost $post, MovePositionInput $input): void
    {
        Versions::check($post, $input->version);
        Api::transaction($this->em, function () use ($post, $input): void {
            $connection = $this->em->getConnection();
            $connection->executeQuery('SELECT id FROM event WHERE id = :id FOR NO KEY UPDATE', ['id' => $post->event->id->toRfc4122()]);
            $order = $this->siblings($post);
            array_splice($order, min($input->position, \count($order)), 0, [$post]);
            foreach ($order as $position => $sibling) {
                if ($sibling === $post) {
                    Versions::bump($connection, 'volunteer_post', $post, $input->version, ['position' => $position]);
                } else {
                    $connection->executeStatement('UPDATE volunteer_post SET position = :position WHERE id = :id', ['position' => $position, 'id' => $sibling->id->toRfc4122()]);
                }
            }
            foreach ($order as $sibling) {
                $this->em->refresh($sibling);
            }
        });
    }

    /**
     * @return list<VolunteerPost> les autres postes de la même équipe, dans l'ordre
     */
    private function siblings(VolunteerPost $post): array
    {
        return array_values(array_filter(
            $this->em->getRepository(VolunteerPost::class)->findBy(['event' => $post->event, 'team' => $post->team], ['position' => 'ASC', 'id' => 'ASC']),
            static fn (VolunteerPost $other): bool => $other !== $post,
        ));
    }

    /**
     * RT-03 : bloqué par un créneau, ou par un souhait encore en cours ; les souhaits déjà déclinés
     * ou retirés partent avec le poste.
     */
    private function delete(VolunteerPost $post): void
    {
        Api::transaction($this->em, function () use ($post): void {
            $blockers = new Blockers();
            foreach ($this->em->getRepository(VolunteerShift::class)->findBy(['post' => $post], ['startsAt' => 'ASC', 'id' => 'ASC']) as $shift) {
                $blockers->add('volunteer_shift', 'volunteer_shift', $shift->id->toRfc4122(), VolunteerView::when($shift->startsAt, $shift->endsAt, $shift->event));
            }
            foreach ($this->em->getRepository(ShiftWish::class)->findBy(['post' => $post], ['startsAt' => 'ASC', 'id' => 'ASC']) as $wish) {
                if (\in_array($wish->status, [WishStatus::Pending, WishStatus::Accepted], true)) {
                    $blockers->add('shift_wish', 'shift_wish', $wish->id->toRfc4122(), VolunteerView::when($wish->startsAt, $wish->endsAt, $post->event));
                } else {
                    $this->em->remove($wish);
                }
            }
            if (!$blockers->isEmpty()) {
                throw $blockers->conflict('has_dependents', 'Ce poste a des créneaux ou des souhaits en cours.');
            }
            $this->em->remove($post);
        });
    }
}

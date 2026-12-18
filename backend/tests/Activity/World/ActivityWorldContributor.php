<?php

declare(strict_types=1);

namespace App\Tests\Activity\World;

use App\Entity\Activity;
use App\Entity\ActivityHost;
use App\Entity\ActivityUpdateRequest;
use App\Entity\Enum\ActivityType;
use App\Entity\Enum\ActivityUpdateKind;
use App\Entity\Enum\ProposalStatus;
use App\Entity\Enum\RequestStatus;
use App\Entity\Enum\SessionAccess;
use App\Entity\Event;
use App\Entity\Location;
use App\Entity\Proposal;
use App\Entity\Session;
use App\Entity\SessionHost;
use App\Entity\TimeSlot;
use App\Entity\User;
use App\Tests\Security\Matrix\Actor;
use App\Tests\Security\World\MatrixWorld;
use App\Tests\Security\World\WorldContributor;

/**
 * Monde de référence C3b, activités (noms de `matrix-drafts/WORLD-NEEDS-b.md`). Complète
 * `EventWorldContributor` (C3a), qui crée déjà `activityA`, `proposalA` et `sessionA`.
 *
 * | Nom | Contenu |
 * |---|---|
 * | `activityUpdateRequestA` | ouverte, contenu : nom, description, type et public visé proposés |
 * | `activityUpdateRequestHostA` | ouverte, ajout d'un animateur hors acteurs |
 * | `activityUpdateRequestDecidedA` | acceptée |
 * | `activityDeclinedA`, `proposalDeclinedA` | activité de AN_PENDING, proposition refusée |
 * | `userHostB`, `activityB`, `activityHostB`, `proposalB`, `sessionHostedB`, `timeSlotHostedB`, `activityUpdateRequestB` | symétriques à `eventB`, animateur hors acteurs |
 */
final class ActivityWorldContributor implements WorldContributor
{
    public function order(): int
    {
        return 30;
    }

    public function build(MatrixWorld $world): void
    {
        $em = $world->em();
        $now = $world->now();
        $em->flush();
        foreach (['activityA', 'activityOtherA', 'activityPendingA'] as $name) {
            HostedWorld::update($world, 'activity', $name, ['usual_duration_minutes' => 120, 'min_participants' => 3, 'special_needs' => 'Salle calme']);
        }
        $activityA = HostedWorld::object($world, 'activityA', Activity::class);
        $em->refresh($activityA);
        $eventA = HostedWorld::event($world, 'eventA');
        $an = $world->user(Actor::AN);

        $this->content($world, 'activityUpdateRequestA', $activityA, $eventA, $an);
        $newHost = HostedWorld::account($world, 'userNewHostA', 'new-host-a@matrix.test', 'Nouvel animateur A');
        $row = new ActivityHost($activityA, $newHost, $now->modify('+1 minute'));
        $em->persist($row);
        $world->set('activityHostNewA', $row);
        $added = new ActivityUpdateRequest($activityA, $eventA, ActivityUpdateKind::HostAdded, $now);
        $added->host = $newHost;
        $added->requestedBy = $an;
        $em->persist($added);
        $world->set('activityUpdateRequestHostA', $added);
        $decided = $this->content($world, 'activityUpdateRequestDecidedA', $activityA, $eventA, $an, RequestStatus::Accepted);
        $decided->decidedBy = $world->user(Actor::GE);
        $decided->decidedAt = $now;

        $declined = $this->activity($world, 'activityDeclinedA', 'Jeu refusé', $world->user(Actor::AN_PENDING));
        $this->proposal($world, 'proposalDeclinedA', $declined, $eventA, $world->user(Actor::AN_PENDING), ProposalStatus::Declined);

        // ---- Association B ----
        $eventB = HostedWorld::event($world, 'eventB');
        $hostB = HostedWorld::account($world, HostedWorld::B_HOST, 'host-b@matrix.test', 'Animatrice B');
        $activityB = $this->activity($world, 'activityB', 'Les Ombres de B', $hostB, 'activityHostB');
        $proposalB = $this->proposal($world, 'proposalB', $activityB, $eventB, $hostB, ProposalStatus::Placed);
        $room = HostedWorld::object($world, 'locationRoomB', Location::class);
        $startsAt = $eventB->startsAt->modify('+8 hours');
        $endsAt = $eventB->startsAt->modify('+10 hours');
        $slot = new TimeSlot($eventB, $room, $startsAt, $endsAt);
        $em->persist($slot);
        $world->set('timeSlotHostedB', $slot);
        $session = new Session($eventB, $activityB, $activityB->name, $activityB->type, $startsAt, $endsAt, $room, $now);
        $session->timeSlot = $slot;
        $session->proposal = $proposalB;
        $session->description = $activityB->description;
        $session->audience = $activityB->audience;
        $session->access = SessionAccess::Registration;
        $session->registrationsOpen = true;
        $session->capacity = 12;
        $session->maxGroupSize = 4;
        $em->persist($session);
        $host = new SessionHost($session, $hostB->getDisplayName());
        $host->user = $hostB;
        $em->persist($host);
        $world->set('sessionHostedB', $session);
        $this->content($world, 'activityUpdateRequestB', $activityB, $eventB, $hostB);
        $em->flush();
    }

    public function applyState(MatrixWorld $world, string $resource, string $state): bool
    {
        if (!\in_array($resource, ['activity', 'activity-update-request'], true)) {
            return false;
        }
        $world->em()->flush();
        if ('no_dependents' === $state) {
            HostedWorld::deleteSessionsOfActivityA($world);
            HostedWorld::update($world, 'proposal', 'proposalA', ['status' => 'withdrawn']);
        } elseif ('decided' === $state) {
            HostedWorld::update($world, 'activity_update_request', 'activityUpdateRequestA', ['status' => 'accepted', 'decided_at' => HostedWorld::sql($world->now())]);
        } elseif (!HostedWorld::eventState($world, $state)) {
            return false;
        }
        $world->em()->clear();

        return true;
    }

    private function content(MatrixWorld $world, string $name, Activity $activity, Event $event, User $author, RequestStatus $status = RequestStatus::Open): ActivityUpdateRequest
    {
        $request = new ActivityUpdateRequest($activity, $event, ActivityUpdateKind::Content, $world->now());
        $request->name = 'Nouveau titre';
        $request->description = '<p>Nouvelle description</p>';
        $request->activityType = ActivityType::Workshop;
        $request->audience = 'Adultes';
        $request->status = $status;
        $request->requestedBy = $author;
        $world->em()->persist($request);
        $world->set($name, $request);

        return $request;
    }

    private function activity(MatrixWorld $world, string $name, string $label, User $host, ?string $hostName = null): Activity
    {
        $activity = new Activity($label, ActivityType::RolePlayingGame, $world->now());
        $activity->description = '<p>'.$label.'</p>';
        $activity->audience = 'À partir de 12 ans';
        $activity->usualDurationMinutes = 120;
        $activity->minParticipants = 3;
        $activity->maxParticipants = 6;
        $activity->requiredEquipment = 'Une table';
        $activity->specialNeeds = 'Salle calme';
        $world->em()->persist($activity);
        $row = new ActivityHost($activity, $host, $world->now());
        $world->em()->persist($row);
        $world->set($name, $activity);
        if (null !== $hostName) {
            $world->set($hostName, $row);
        }

        return $activity;
    }

    private function proposal(MatrixWorld $world, string $name, Activity $activity, Event $event, User $author, ProposalStatus $status): Proposal
    {
        $proposal = new Proposal($activity, $event, $world->now());
        $proposal->submittedBy = $author;
        $proposal->status = $status;
        $proposal->message = 'Le samedi si possible';
        $proposal->organizerMessage = 'Merci';
        $proposal->decidedAt = $world->now();
        $world->em()->persist($proposal);
        $world->set($name, $proposal);

        return $proposal;
    }
}

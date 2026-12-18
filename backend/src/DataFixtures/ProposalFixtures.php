<?php

declare(strict_types=1);

namespace App\DataFixtures;

use App\Entity\Activity;
use App\Entity\ActivityHost;
use App\Entity\ActivityUpdateRequest;
use App\Entity\Enum\ActivityType;
use App\Entity\Enum\ActivityUpdateKind;
use App\Entity\Enum\ProposalStatus;
use App\Entity\Event;
use App\Entity\Proposal;
use App\Entity\ProposalSuggestion;
use App\Entity\Session;
use App\Entity\SessionCancellationRequest;
use App\Entity\TimeSlot;
use App\Entity\User;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;

/**
 * Propositions en attente de l'évènement principal (celle déjà placée vient de `ScheduleFixtures`) :
 * une soumise avec deux suggestions, une retenue, une refusée, une retirée, une mise à jour à valider
 * sur l'activité placée d'Anouk, et sa demande d'annulation pour la table ronde, qui recoupe sa
 * partie (l'alerte `host_overlap` des données d'exemple).
 */
final class ProposalFixtures extends Fixture implements DependentFixtureInterface
{
    /** [compte, activité, type, description, participants, état, message, réponse, créneaux suggérés] */
    private const array PROPOSALS = [
        ['AN', 'Initiation au jeu de rôle', ActivityType::RolePlayingGame, '<p>Une heure pour découvrir le jeu de rôle, sans rien connaître.</p>', 6, ProposalStatus::Submitted, 'Je peux enchaîner plusieurs tables.', null, ['hedy-1', 'hedy-2']],
        ['PA', 'Atelier origami', ActivityType::Workshop, '<p>Grues, dragons et boîtes en papier.</p>', 10, ProposalStatus::Shortlisted, 'Je fournis le papier.', 'Une très bonne idée, nous cherchons le bon créneau.', ['ada-3']],
        ['BE', 'Tournoi d\'échecs éclair', ActivityType::BoardGame, '<p>Sept rondes de cinq minutes.</p>', 16, ProposalStatus::Declined, null, 'Le programme compte déjà beaucoup de jeux cette année.', []],
        ['PA', 'Lecture de contes', ActivityType::Talk, '<p>Contes d\'ici et d\'ailleurs, à voix haute.</p>', 25, ProposalStatus::Withdrawn, 'Finalement, je ne suis pas disponible.', null, []],
    ];

    public function __construct(private readonly ReferenceDate $referenceDate)
    {
    }

    public function getDependencies(): array
    {
        return [ScheduleFixtures::class];
    }

    public function load(ObjectManager $manager): void
    {
        $event = $this->getReference(EventFixtures::MAIN, Event::class);
        foreach (self::PROPOSALS as $index => [$account, $name, $type, $description, $seats, $status, $message, $answer, $slots]) {
            $user = $this->getReference(AccountFixtures::ref($account), User::class);
            $submittedAt = $this->referenceDate->at('-'.(12 - $index).' days 20:00', EventFixtures::TIMEZONE);
            $activity = new Activity($name, $type, $submittedAt);
            $activity->description = $description;
            $activity->audience = 'Tout public';
            $activity->maxParticipants = $seats;
            $activity->usualDurationMinutes = 120;
            $manager->persist($activity);
            $manager->persist(new ActivityHost($activity, $user, $submittedAt));

            $proposal = new Proposal($activity, $event, $submittedAt);
            $proposal->submittedBy = $user;
            $proposal->status = $status;
            $proposal->message = $message;
            $proposal->organizerMessage = $answer;
            $proposal->decidedAt = \in_array($status, [ProposalStatus::Submitted, ProposalStatus::Withdrawn], true) ? null : $submittedAt->modify('+3 days');
            $manager->persist($proposal);
            foreach ($slots as $position => $code) {
                $suggestion = new ProposalSuggestion($proposal);
                $suggestion->timeSlot = $this->getReference(ScheduleFixtures::slot($code), TimeSlot::class);
                $suggestion->position = $position;
                $manager->persist($suggestion);
            }
        }

        $placed = $this->getReference(ScheduleFixtures::activity('esteren'), Activity::class);
        $placed->description = '<p>Une aventure dans la péninsule de Tri-Kazel, personnages fournis et prêts à jouer.</p>';
        $request = new ActivityUpdateRequest($placed, $event, ActivityUpdateKind::Content, $this->referenceDate->at('-1 day 18:30', EventFixtures::TIMEZONE));
        $request->requestedBy = $this->getReference(AccountFixtures::ref('AN'), User::class);
        $request->name = $placed->name;
        $request->activityType = $placed->type;
        $request->description = $placed->description;
        $request->audience = $placed->audience;
        $manager->persist($request);

        $cancellation = new SessionCancellationRequest($this->getReference(ScheduleFixtures::session('round-table'), Session::class), $this->referenceDate->at('-1 day 21:00', EventFixtures::TIMEZONE));
        $cancellation->requestedBy = $this->getReference(AccountFixtures::ref('AN'), User::class);
        $cancellation->reason = 'J\'anime déjà une partie à cette heure-là : je ne pourrai pas être aux deux.';
        $manager->persist($cancellation);
        $manager->flush();
    }
}

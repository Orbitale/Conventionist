<?php

declare(strict_types=1);

namespace App\State\Volunteer;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Account\Invitation\InvitationManager;
use App\ApiResource\Volunteer\UpdateVolunteerTeamInput;
use App\ApiResource\Volunteer\VolunteerTeamInput;
use App\ApiResource\Volunteer\VolunteerTeamView;
use App\Domain\Venue\Blockers;
use App\Domain\Volunteer\Audit\Ref\Event as EventRef;
use App\Domain\Volunteer\Audit\Ref\VolunteerTeam as TeamRef;
use App\Entity\Event;
use App\Entity\TeamLead;
use App\Entity\VolunteerPost;
use App\Entity\VolunteerTeam;
use App\Security\Audit\AuditLogger;
use App\State\Common\SubjectProvider;
use App\State\Common\Versions;
use App\State\Event\Api;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Équipes et responsables (BENO-01). Un responsable s'ajoute par invitation (`team_lead`), jamais
 * directement (SEC-22).
 *
 * @implements ProcessorInterface<mixed, VolunteerTeamView|null>
 */
final readonly class VolunteerTeamProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private SubjectProvider $subjects,
        private VolunteerView $view,
        private InvitationManager $invitations,
        private AuditLogger $audit,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ?VolunteerTeamView
    {
        switch (Api::operationId($operation)) {
            case 'createVolunteerTeam':
                \assert($data instanceof VolunteerTeamInput);
                $team = $this->create($this->subjects->require(Event::class, $uriVariables), $data);
                break;
            case 'updateVolunteerTeam':
                \assert($data instanceof UpdateVolunteerTeamInput);
                $team = $this->subjects->require(VolunteerTeam::class, $uriVariables);
                Versions::guarded($this->em, $team, $data->version, static function () use ($team, $data): void {
                    $team->name = trim($data->name);
                    $team->color = strtolower($data->color);
                    $team->description = VolunteerApplications::text($data->description);
                });
                break;
            case 'deleteVolunteerTeam':
                $this->delete($this->subjects->require(VolunteerTeam::class, $uriVariables));

                return null;
            case 'removeTeamLead':
                $this->removeLead($this->subjects->require(TeamLead::class, $uriVariables));

                return null;
            default:
                throw new \LogicException('Opération inattendue.');
        }

        return $this->view->teams([$team], true)[0];
    }

    private function create(Event $event, VolunteerTeamInput $input): VolunteerTeam
    {
        return Api::transaction($this->em, function () use ($event, $input): VolunteerTeam {
            $team = new VolunteerTeam($event, trim($input->name), strtolower($input->color));
            $team->description = VolunteerApplications::text($input->description);
            $team->position = 1 + (int) $this->em->createQuery(\sprintf('SELECT COALESCE(MAX(t.position), -1) FROM %s t WHERE t.event = :event', VolunteerTeam::class))->setParameter('event', $event)->getSingleScalarResult();
            $this->em->persist($team);

            return $team;
        });
    }

    /** RT-03 : une équipe qui a des postes ne se supprime pas ; ses responsables, si. */
    private function delete(VolunteerTeam $team): void
    {
        Api::transaction($this->em, function () use ($team): void {
            $blockers = new Blockers();
            foreach ($this->em->getRepository(VolunteerPost::class)->findBy(['team' => $team], ['position' => 'ASC', 'id' => 'ASC']) as $post) {
                $blockers->add('volunteer_post', 'volunteer_post', $post->id->toRfc4122(), $post->name);
            }
            if (!$blockers->isEmpty()) {
                throw $blockers->conflict('has_dependents', 'Cette équipe a des postes : déplacez-les ou supprimez-les d\'abord.');
            }
            $this->invitations->revokeAllForTarget(TeamLeadInvitationType::CODE, $team);
            $this->audit->log('volunteer.team.deleted', new TeamRef($team->id), ['name' => $team->name], new EventRef($team->event->id));
            $this->em->remove($team);
        });
    }

    private function removeLead(TeamLead $lead): void
    {
        Api::transaction($this->em, function () use ($lead): void {
            $this->audit->log('volunteer.team_lead.removed', new TeamRef($lead->team->id), ['userId' => $lead->user->getId()->toRfc4122()], new EventRef($lead->team->event->id));
            $this->em->remove($lead);
        });
    }
}

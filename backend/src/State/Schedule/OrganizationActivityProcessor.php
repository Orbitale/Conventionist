<?php

declare(strict_types=1);

namespace App\State\Schedule;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Account\Invitation\InvitationManager;
use App\ApiResource\Schedule\OrganizationActivity;
use App\ApiResource\Schedule\UpdateOrganizationActivityInput;
use App\Domain\Schedule\Seats;
use App\Entity\Activity;
use App\Entity\Enum\SessionStatus;
use App\Entity\Session;
use App\Entity\SessionHost;
use App\Security\Http\ApiProblemException;
use App\State\Event\Api;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;

/**
 * Activités de l'organisation (PROG-05) : modification et suppression par les gestionnaires de
 * l'évènement propriétaire.
 *
 * @implements ProcessorInterface<mixed, OrganizationActivity|null>
 */
final readonly class OrganizationActivityProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private ScheduleView $view,
        private SessionPlacement $placement,
        private InvitationManager $invitations,
        private ClockInterface $clock,
        #[Autowire(service: 'html_sanitizer.sanitizer.app.rich_text_sanitizer')]
        private HtmlSanitizerInterface $sanitizer,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ?OrganizationActivity
    {
        $uuid = Api::uuid($uriVariables['id'] ?? null) ?? throw Api::notFound();

        return Api::transaction($this->em, function () use ($uuid, $data): ?OrganizationActivity {
            $activity = $this->em->find(Activity::class, $uuid);
            if (null === $activity || null === $activity->organizerEvent) {
                throw Api::notFound();
            }
            $this->placement->lockOrganizationActivity($activity);
            if ($data instanceof UpdateOrganizationActivityInput) {
                return $this->update($activity, $data);
            }
            $this->delete($activity);

            return null;
        });
    }

    /**
     * Les gestionnaires sont les validateurs de leurs propres activités : la copie figée des
     * séances planifiées non commencées suit la modification (PROG-R6, PROP-14) ; les séances
     * passées ou annulées gardent ce qui était affiché.
     */
    private function update(Activity $activity, UpdateOrganizationActivityInput $input): OrganizationActivity
    {
        Api::checkVersion($activity->version, $input->version);
        $previousHost = $activity->hostDisplayName;
        $activity->name = Api::name($input->name);
        $activity->type = $input->type;
        $activity->description = null === $input->description || '' === trim($input->description) ? null : (trim($this->sanitizer->sanitize($input->description)) ?: null);
        $activity->audience = self::text($input->audience);
        $activity->hostDisplayName = self::text($input->hostDisplayName);

        $now = $this->clock->now();
        foreach ($this->em->getRepository(Session::class)->findBy(['activity' => $activity, 'status' => SessionStatus::Planned]) as $session) {
            if (Seats::hasStarted($session->startsAt, $now)) {
                continue;
            }
            $session->title = $activity->name;
            $session->activityType = $activity->type;
            $session->description = $activity->description;
            $session->audience = $activity->audience;
            $this->renameFreeHost($session, $previousHost, $activity->hostDisplayName);
        }
        $this->em->flush();

        return $this->view->activity($activity);
    }

    /**
     * Le nom d'animateur en texte libre fait partie de la copie figée : sa ligne (sans compte) suit.
     */
    private function renameFreeHost(Session $session, ?string $previous, ?string $current): void
    {
        if ($previous === $current) {
            return;
        }
        $hosts = $this->em->getRepository(SessionHost::class)->findBy(['session' => $session], ['position' => 'ASC']);
        $free = array_find($hosts, static fn (SessionHost $host): bool => null === $host->user && $host->displayName === $previous);
        if (null !== $free && null === $current) {
            $this->em->remove($free);
        } elseif (null !== $free) {
            $free->displayName = $current;
        } elseif (null !== $current) {
            $host = new SessionHost($session, $current);
            $host->position = ([] === $hosts ? 0 : $hosts[0]->position) - 1;
            $this->em->persist($host);
        }
    }

    /**
     * RT-03 : une activité qui a (ou a eu) une séance ne se supprime pas.
     */
    private function delete(Activity $activity): void
    {
        $sessions = (int) $this->em->createQuery(\sprintf('SELECT COUNT(s.id) FROM %s s WHERE s.activity = :activity', Session::class))->setParameter('activity', $activity)->getSingleScalarResult();
        if ($sessions > 0) {
            throw ApiProblemException::conflict('has_dependents', 'Cette activité a des séances.', ['blockers' => [['code' => 'sessions', 'objectType' => 'Session', 'objectId' => null, 'label' => (string) $sessions, 'count' => $sessions]], 'hiddenCount' => 0]);
        }
        $this->invitations->revokeAllForTarget(GuestHostInvitationType::CODE, $activity);
        $this->em->remove($activity);
        $this->em->flush();
    }

    private static function text(?string $value): ?string
    {
        return null === $value || '' === trim($value) ? null : trim($value);
    }
}

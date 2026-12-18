<?php

declare(strict_types=1);

namespace App\State\Event;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Account\Invitation\InvitationManager;
use App\Account\Mail\MailTemplate;
use App\Account\Mail\TransactionalMailer;
use App\ApiResource\Event\EventDisplayedMaps;
use App\ApiResource\Event\EventReschedule;
use App\ApiResource\Event\RescheduleEventInput;
use App\ApiResource\Event\SetEventDisplayedMapsInput;
use App\ApiResource\Event\ShiftWarning;
use App\Domain\Event\Audit\EventAudit;
use App\Domain\Event\EventLifecycle;
use App\Domain\Event\ManagerRemovalRule;
use App\Domain\Schedule\EventDays;
use App\Entity\Event;
use App\Entity\EventManager;
use App\Entity\EventMap;
use App\Entity\Session;
use App\Entity\TimeSlot;
use App\Entity\User;
use App\Entity\VenueMap;
use App\Entity\VolunteerShift;
use App\Security\Demo\DemoMode;
use App\Security\Http\ApiProblemException;
use App\Security\Http\Violations;
use App\Security\Session\CurrentSession;
use App\State\Schedule\HostChangeNotifier;
use App\State\Schedule\SessionPlacement;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Écritures annexes d'un évènement : plans affichés (EVT-07), retrait d'un gestionnaire (EVT-08,
 * ROL-04), changement de dates et de fuseau (EVT-09, EVT-04).
 *
 * @implements ProcessorInterface<mixed, EventDisplayedMaps|EventReschedule|null>
 */
final readonly class EventExtrasProcessor implements ProcessorInterface
{
    public const int WARNING_DAYS = 7;
    public const int LISTED = 50;

    public function __construct(
        private EntityManagerInterface $em,
        private EventView $view,
        private EventAccess $access,
        private SessionPlacement $placement,
        private CurrentSession $session,
        private EventAudit $audit,
        private TransactionalMailer $mailer,
        private DemoMode $demo,
        private ClockInterface $clock,
        private InvitationManager $invitations,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): EventDisplayedMaps|EventReschedule|null
    {
        $id = Api::operationId($operation);
        $uuid = Api::uuid($uriVariables['id'] ?? null) ?? throw Api::notFound();

        $removed = null;
        $result = Api::transaction($this->em, function () use ($id, $uuid, $data, $context, &$removed): EventDisplayedMaps|EventReschedule|null {
            if ('removeEventManager' === $id) {
                $removed = $this->em->find(EventManager::class, $uuid) ?? throw Api::notFound();
                $this->removeManager($removed);

                return null;
            }
            $event = $this->em->find(Event::class, $uuid) ?? throw Api::notFound();

            return match (true) {
                $data instanceof SetEventDisplayedMapsInput => $this->setDisplayedMaps($event, $data),
                $data instanceof RescheduleEventInput => $this->reschedule($event, $data, Api::flag($context, 'dryRun')),
                default => throw new \LogicException(\sprintf('Opération non prise en charge : %s.', $id)),
            };
        });
        if (null !== $removed) {
            $this->notifyRemoval($removed);
        }

        return $result;
    }

    /**
     * EVT-07, PLAN-11, SEC-07 : seuls des plans **publiés du lieu de l'évènement** sont affichables ;
     * tout autre identifiant (brouillon, autre lieu, inconnu) reçoit la même erreur de validation.
     */
    private function setDisplayedMaps(Event $event, SetEventDisplayedMapsInput $input): EventDisplayedMaps
    {
        $this->placement->lock($event);
        Api::checkVersion($event->version, $input->version);

        $maps = [];
        foreach ($input->mapIds as $index => $mapId) {
            $map = $this->em->find(VenueMap::class, $mapId);
            if (null === $map || !$map->published || !$map->venue->id->equals($event->venue->id)) {
                Violations::fail([\sprintf('mapIds[%d]', $index) => 'map.unknown']);
            }
            if (isset($maps[$map->id->toRfc4122()])) {
                Violations::fail([\sprintf('mapIds[%d]', $index) => 'map.duplicate']);
            }
            $maps[$map->id->toRfc4122()] = $map;
        }

        // La composition change : la version de l'évènement avance, sous contrôle de la version lue.
        $updated = $this->em->getConnection()->executeStatement('UPDATE event SET version = version + 1 WHERE id = :id AND version = :version', ['id' => $event->id->toRfc4122(), 'version' => $input->version]);
        if (1 !== $updated) {
            throw Api::stale();
        }
        $this->em->createQuery(\sprintf('DELETE FROM %s em WHERE em.event = :event', EventMap::class))->setParameter('event', $event)->execute();
        $position = 0;
        foreach ($maps as $map) {
            $row = new EventMap($event, $map);
            $row->position = $position++;
            $this->em->persist($row);
        }
        $this->em->flush();
        $this->em->refresh($event);

        return $this->view->displayedMaps($event);
    }

    /**
     * ROL-04 : jamais le dernier gestionnaire ; un gestionnaire ajouté depuis moins de 7 jours ne
     * retire pas un plus ancien. Le retrait vaut immédiatement (SEC-11) et est journalisé (EVT-15).
     */
    private function removeManager(EventManager $manager): void
    {
        $event = $manager->event;
        $this->placement->lock($event);
        $actor = $this->session->requireUser();
        if ($this->demo->isEnabled() && $manager->user->isDemo() && !$manager->user->getId()->equals($actor->getId())) {
            // DEMO-03 : les comptes de démonstration restent gestionnaires des évènements d'exemple.
            throw ApiProblemException::forbidden('demo_locked', 'Un compte de démonstration ne peut pas être retiré.');
        }
        $actorRow = $this->access->managerRow($event, $actor);
        $refusal = ManagerRemovalRule::refusal($actorRow?->addedAt, $manager->addedAt, \count($this->access->managers($event)), $this->clock->now());
        if (null !== $refusal) {
            throw ApiProblemException::conflict($refusal, ManagerRemovalRule::LAST_MANAGER === $refusal ? 'Un évènement garde au moins un gestionnaire.' : 'Un gestionnaire ajouté depuis moins de 7 jours ne peut pas retirer un gestionnaire plus ancien.');
        }
        $this->audit->log('event.manager.removed', $event, $manager->user, ['self' => $manager->user->getId()->equals($actor->getId())], $actor);
        $this->em->remove($manager);
        $this->invitations->revokeSentBy($manager->user, $event);
    }

    /**
     * ROL-04, NOTIF-07 : les gestionnaires restants et la personne retirée sont prévenus — jamais
     * l'auteur du retrait.
     */
    private function notifyRemoval(EventManager $removed): void
    {
        $actor = $this->session->requireUser();
        $template = new MailTemplate('manager_removed', ['object' => TransactionalMailer::objectName($removed->event->name), 'name' => $removed->user->getDisplayName()], null, HostChangeNotifier::DOMAIN);
        foreach ([...array_map(static fn (EventManager $m): User => $m->user, $this->access->managers($removed->event)), $removed->user] as $recipient) {
            if ($recipient->isActive() && !$recipient->getId()->equals($actor->getId())) {
                $this->mailer->toAccount($recipient, $template);
            }
        }
    }

    /**
     * EVT-09 : refusé si des créneaux du programme sortent des nouvelles dates (liste) ; les
     * créneaux bénévoles ne bloquent pas — ceux à plus de 7 jours sont listés en avertissement.
     * EVT-04 : le fuseau est verrouillé une fois l'évènement publié ; avant, le changement conserve
     * les heures locales du programme. `dryRun=true` calcule sans rien écrire.
     */
    private function reschedule(Event $event, RescheduleEventInput $input, bool $dryRun): EventReschedule
    {
        $this->placement->lock($event);
        Api::checkVersion($event->version, $input->version);
        if ($input->endsAt <= $input->startsAt) {
            Violations::fail(['endsAt' => 'range.invalid']);
        }
        $timezoneChanged = $input->timezone !== $event->timezone;
        if ($timezoneChanged && !EventLifecycle::canPublish($event->status)) {
            throw ApiProblemException::conflict('timezone_locked', 'Le fuseau n\'est plus modifiable une fois l\'évènement publié.');
        }

        $from = $event->timezone;
        $to = $input->timezone;
        $local = static fn (\DateTimeImmutable $instant): \DateTimeImmutable => $timezoneChanged ? EventDays::keepLocalTime($instant, $from, $to) : $instant;
        $zone = new \DateTimeZone($to);

        /** @var list<TimeSlot> $slots */
        $slots = $this->em->getRepository(TimeSlot::class)->findBy(['event' => $event], ['startsAt' => 'ASC']);
        $outside = [];
        foreach ($slots as $slot) {
            if ($local($slot->startsAt) < $input->startsAt || $local($slot->endsAt) > $input->endsAt) {
                $outside[] = ['id' => $slot->id->toRfc4122(), 'locationId' => $slot->location->id->toRfc4122(), 'startsAt' => $local($slot->startsAt)->setTimezone($zone)->format(\DATE_ATOM), 'endsAt' => $local($slot->endsAt)->setTimezone($zone)->format(\DATE_ATOM)];
            }
        }
        if ([] !== $outside) {
            throw ApiProblemException::conflict('slots_out_of_range', 'Des créneaux du programme sortiraient des nouvelles dates.', ['slots' => \array_slice($outside, 0, self::LISTED), 'count' => \count($outside)]);
        }

        /** @var list<VolunteerShift> $shifts */
        $shifts = $this->em->getRepository(VolunteerShift::class)->findBy(['event' => $event], ['startsAt' => 'ASC']);
        $earliest = $input->startsAt->modify(\sprintf('-%d days', self::WARNING_DAYS));
        $latest = $input->endsAt->modify(\sprintf('+%d days', self::WARNING_DAYS));
        $warnings = [];
        foreach ($shifts as $shift) {
            if ($local($shift->endsAt) < $earliest || $local($shift->startsAt) > $latest) {
                $warnings[] = new ShiftWarning($shift->id, $shift->post->name, $local($shift->startsAt)->setTimezone($zone), $local($shift->endsAt)->setTimezone($zone));
            }
        }
        if ($dryRun) {
            return new EventReschedule(false, $warnings);
        }

        if ($timezoneChanged) {
            foreach ($slots as $slot) {
                $slot->startsAt = $local($slot->startsAt);
                $slot->endsAt = $local($slot->endsAt);
            }
            foreach ($this->em->getRepository(Session::class)->findBy(['event' => $event]) as $session) {
                $session->startsAt = $local($session->startsAt);
                $session->endsAt = $local($session->endsAt);
            }
            foreach ($shifts as $shift) {
                $shift->startsAt = $local($shift->startsAt);
                $shift->endsAt = $local($shift->endsAt);
            }
            // Dates limites et date d'ouverture (EVT-05) : heures locales conservées elles aussi.
            $event->proposalsDeadline = null === $event->proposalsDeadline ? null : $local($event->proposalsDeadline);
            $event->registrationsOpenAt = null === $event->registrationsOpenAt ? null : $local($event->registrationsOpenAt);
            $event->volunteerApplicationsDeadline = null === $event->volunteerApplicationsDeadline ? null : $local($event->volunteerApplicationsDeadline);
        }
        $event->startsAt = $input->startsAt;
        $event->endsAt = $input->endsAt;
        $event->timezone = $input->timezone;
        $this->em->flush();
        $this->audit->log('event.event.rescheduled', $event, data: ['timezoneChanged' => $timezoneChanged]);

        return new EventReschedule(true, $warnings);
    }
}

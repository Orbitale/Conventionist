<?php

declare(strict_types=1);

namespace App\State\Registration;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Account\Email\EmailCanonicalizer;
use App\ApiResource\Registration\RegistrantSelectionInput;
use App\ApiResource\Registration\RegistrationBlockForManager;
use App\ApiResource\Registration\RegistrationBulkResult;
use App\Domain\Registration\Audit\HostingAudit;
use App\Domain\Schedule\Seats;
use App\Entity\Enum\RegistrationStatus;
use App\Entity\Event;
use App\Entity\Registration;
use App\Entity\RegistrationBlock;
use App\Entity\User;
use App\Security\Http\ApiProblemException;
use App\Security\Http\Violations;
use App\Security\Session\CurrentSession;
use App\State\Activity\ActivityWriter;
use App\State\Activity\Locks;
use App\State\Event\Api;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Actions d'un gestionnaire sur une **personne** de l'évènement (INS-12) : annuler toutes ses
 * inscriptions à venir, la bloquer, lever le blocage.
 *
 * @implements ProcessorInterface<mixed, RegistrationBulkResult|RegistrationBlockForManager|null>
 */
final readonly class RegistrantProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private RegistrationReader $registrations,
        private RegistrationBook $book,
        private RegistrationView $view,
        private RegistrationMailer $mailer,
        private Locks $locks,
        private CurrentSession $session,
        private HostingAudit $audit,
        private ClockInterface $clock,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): RegistrationBulkResult|RegistrationBlockForManager|null
    {
        $uuid = Api::uuid($uriVariables['id'] ?? null) ?? throw Api::notFound();
        if (!$data instanceof RegistrantSelectionInput) {
            Api::transaction($this->em, function () use ($uuid): void {
                $block = $this->em->find(RegistrationBlock::class, $uuid) ?? throw Api::notFound();
                $this->audit->log('registration.block.removed', $block, scope: $block->event);
                $this->em->remove($block);
            });

            return null;
        }

        $event = $this->em->find(Event::class, $uuid) ?? throw Api::notFound();
        [$user, $email] = $this->person($event, $data);
        if ('createRegistrationBlock' === Api::operationId($operation)) {
            return $this->view->block(Api::transaction($this->em, fn (): RegistrationBlock => $this->block($event, $user, $email)));
        }

        $reason = ActivityWriter::text($data->reason);
        $cancelled = Api::transaction($this->em, fn (): array => $this->cancelAll($event, $email, $reason));
        foreach ($cancelled as [$registration, $notify]) {
            if ($notify) {
                $this->mailer->notify($registration, 'registration_cancelled', $reason);
            }
        }

        return new RegistrationBulkResult(\count($cancelled));
    }

    /**
     * SEC-22 : un compte ne se désigne que s'il est inscrit à cet évènement ; sinon même refus qu'un
     * identifiant inconnu. Une adresse n'apprend jamais si un compte existe.
     *
     * @return array{User|null, string}
     */
    private function person(Event $event, RegistrantSelectionInput $input): array
    {
        if ((null === $input->userId) === (null === $input->email)) {
            Violations::fail(['userId' => null === $input->userId ? 'registrant.required' : 'registrant.ambiguous']);
        }
        if (null !== $input->userId) {
            $user = $this->registrations->isRegistrant($event, $input->userId) ? $this->em->find(User::class, $input->userId) : null;
            if (null === $user || $user->isDeleted()) {
                Violations::fail(['userId' => 'registrant.unknown']);
            }

            return [$user, $user->getEmail()];
        }
        $email = EmailCanonicalizer::tryCanonicalize((string) $input->email);
        if (null === $email) {
            Violations::fail(['email' => 'email.invalid']);
        }

        return [null, $email];
    }

    private function block(Event $event, ?User $user, string $email): RegistrationBlock
    {
        $this->locks->sharedEvent($event);
        $this->locks->key('registration-block:'.$event->id->toRfc4122());
        $existing = $this->em->getRepository(RegistrationBlock::class)->findOneBy(['event' => $event] + (null === $user ? ['emailCanonical' => $email] : ['user' => $user]));
        if (null !== $existing) {
            throw ApiProblemException::conflict('block_exists', 'Cette personne est déjà bloquée.', ['blockId' => $existing->id->toRfc4122()]);
        }
        $block = new RegistrationBlock($event, $this->clock->now());
        $block->user = $user;
        $block->emailCanonical = null === $user ? $email : null;
        $block->createdBy = $this->session->requireUser();
        $this->em->persist($block);
        $this->audit->log('registration.block.added', $block, ['kind' => null === $user ? 'email' : 'account'], scope: $event);

        return $block;
    }

    /**
     * Séances non commencées. Une inscription modifiée entre-temps est relue sous le verrou de la
     * personne : aucune n'est oubliée.
     *
     * @return list<array{Registration, bool}> inscription, à prévenir ou non
     */
    private function cancelAll(Event $event, string $email, ?string $reason): array
    {
        $this->locks->sharedEvent($event);
        $this->locks->key('registrant:'.$event->id->toRfc4122().':'.$email);
        $now = $this->clock->now();
        $cancelled = [];
        foreach ($this->registrations->activeOfPerson($event, $email) as $registration) {
            if (Seats::hasStarted($registration->session->startsAt, $now)) {
                continue;
            }
            $notify = RegistrationStatus::Confirmed === $registration->status;
            $this->book->markCancelled($registration, RegistrationStatus::CancelledByOrganizer, $reason);
            $cancelled[] = [$registration, $notify];
        }
        $this->audit->log('registration.registrant.cancelled', $event, ['registrations' => \count($cancelled)], scope: $event);

        return $cancelled;
    }
}

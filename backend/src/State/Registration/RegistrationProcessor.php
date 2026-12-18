<?php

declare(strict_types=1);

namespace App\State\Registration;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Account\Email\EmailCanonicalizer;
use App\ApiResource\Common\ReasonInput;
use App\ApiResource\Common\VersionInput;
use App\ApiResource\Registration\AddAttendeeInput;
use App\ApiResource\Registration\AddRegistrationManuallyInput;
use App\ApiResource\Registration\AttendanceInput;
use App\ApiResource\Registration\AttendeeForHost;
use App\ApiResource\Registration\MyRegistration;
use App\ApiResource\Registration\RegisterToSessionInput;
use App\ApiResource\Registration\RegistrationForManager;
use App\ApiResource\Registration\RegistrationReceipt;
use App\ApiResource\Registration\UpdateMyRegistrationInput;
use App\Domain\Registration\Audit\HostingAudit;
use App\Entity\Enum\RegistrationOrigin;
use App\Entity\Registration;
use App\Entity\Session;
use App\Entity\User;
use App\Security\Demo\DemoMode;
use App\Security\Http\Violations;
use App\Security\RateLimit\RateLimitGuard;
use App\Security\Session\CurrentSession;
use App\State\Activity\ActivityWriter;
use App\State\Event\Api;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Écritures sur une inscription : demande du public (INS-01 à INS-04, INS-11), titulaire (INS-07),
 * animateur (PROP-10) et gestionnaire (INS-08). Les règles sont dans `RegistrationBook`.
 *
 * @implements ProcessorInterface<mixed, RegistrationReceipt|MyRegistration|AttendeeForHost|RegistrationForManager>
 */
final readonly class RegistrationProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private RegistrationBook $book,
        private RegistrationView $view,
        private RegistrationMailer $mailer,
        private CurrentSession $session,
        private RateLimitGuard $rateLimit,
        private DemoMode $demo,
        private HostingAudit $audit,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): RegistrationReceipt|MyRegistration|AttendeeForHost|RegistrationForManager
    {
        $id = Api::operationId($operation);
        $uuid = Api::uuid($uriVariables['id'] ?? null) ?? throw Api::notFound();
        if ($data instanceof RegisterToSessionInput) {
            $user = $this->session->user();

            return null === $user ? $this->requestByEmail($uuid, $data) : $this->registerAccount($uuid, $data, $user);
        }

        if ('updateMyRegistration' === $id || 'cancelMyRegistration' === $id) {
            $registration = Api::transaction($this->em, function () use ($uuid, $data): Registration {
                $registration = $this->registration($uuid);
                if ($data instanceof UpdateMyRegistrationInput) {
                    $this->book->update($registration, $data->name, $data->partySize, $data->companions, $data->version);
                } elseif ($data instanceof VersionInput) {
                    $this->book->cancelOwn($registration, $data->version);
                }

                return $registration;
            });

            return $this->view->mine([$registration])[0];
        }

        $registration = match (true) {
            $data instanceof AddAttendeeInput, $data instanceof AddRegistrationManuallyInput => $this->addManually($uuid, $data),
            $data instanceof ReasonInput => $this->cancel($uuid, ActivityWriter::text($data->reason), 'cancelAttendee' === $id),
            $data instanceof AttendanceInput => Api::transaction($this->em, function () use ($uuid, $data): Registration {
                $registration = $this->registration($uuid);
                $this->book->checkIn($registration, $data->present);

                return $registration;
            }),
            default => throw new \LogicException(\sprintf('Opération non prise en charge : %s.', $id)),
        };

        return \in_array($id, ['addAttendeeOnSite', 'cancelAttendee', 'checkInAttendee'], true) ? $this->view->forHost([$registration])[0] : $this->view->forManager([$registration])[0];
    }

    private function registerAccount(Uuid $sessionId, RegisterToSessionInput $input, User $user): RegistrationReceipt
    {
        $registration = Api::transaction($this->em, fn (): Registration => $this->book->register($this->findSession($sessionId), $input, $user));
        $this->mailer->confirmed($registration);

        return new RegistrationReceipt('confirmed', $registration->id);
    }

    private function requestByEmail(Uuid $sessionId, RegisterToSessionInput $input): RegistrationReceipt
    {
        $this->rateLimit->consume('public_form_ip', $this->rateLimit->clientKey());
        if (null !== $input->website && '' !== $input->website) {
            // Pot de miel (SEC-09) : même réponse, sans effet.
            return new RegistrationReceipt('confirmation_sent');
        }
        $email = null === $input->email || '' === trim($input->email) ? null : EmailCanonicalizer::tryCanonicalize($input->email);
        if (null === $email) {
            Violations::fail(['email' => null === $input->email || '' === trim($input->email) ? 'email.required' : 'email.invalid']);
        }
        if (!$this->demo->acceptsAddress($email)) {
            Violations::fail(['email' => 'email.demo_domain']);
        }

        $session = $this->findSession($sessionId);
        $request = Api::transaction($this->em, fn (): RegistrationRequest => $this->book->request($session, $input, $email));
        $demoLink = null;
        if (null !== $request->registration && null !== $request->token) {
            $demoLink = $this->mailer->confirmation($request->registration, $request->token)->demoLink;
        } elseif (null !== $request->existing) {
            $this->mailer->alreadyRegistered($request->existing);
        } elseif ($request->limitReached) {
            $this->mailer->limitReached($session, $email, $input->locale);
        }

        return new RegistrationReceipt('confirmation_sent', demoLink: $demoLink);
    }

    private function addManually(Uuid $sessionId, AddAttendeeInput|AddRegistrationManuallyInput $input): Registration
    {
        $locale = $this->session->requireUser()->getLocale();

        return Api::transaction($this->em, function () use ($sessionId, $input, $locale): Registration {
            $session = $this->findSession($sessionId);
            if ($input instanceof AddAttendeeInput) {
                return $this->book->addManually($session, $input->name, $input->partySize, RegistrationOrigin::Host, $locale);
            }
            $registration = $this->book->addManually($session, $input->name, $input->partySize, RegistrationOrigin::Manager, $locale, ActivityWriter::text($input->contact), $input->overrideCapacity);
            $this->audit->log('registration.registration.added', $registration, ['partySize' => $input->partySize, 'override' => $input->overrideCapacity], scope: $session->event);

            return $registration;
        });
    }

    private function cancel(Uuid $id, ?string $reason, bool $byHost): Registration
    {
        $notify = false;
        $registration = Api::transaction($this->em, function () use ($id, $reason, $byHost, &$notify): Registration {
            $registration = $this->registration($id);
            $notify = $this->book->cancelByOrganizer($registration, $reason);
            $this->audit->log('registration.registration.cancelled', $registration, ['byHost' => $byHost], scope: $registration->session->event);

            return $registration;
        });
        if ($notify) {
            $this->mailer->notify($registration, 'registration_cancelled', $reason);
        }

        return $registration;
    }

    private function registration(Uuid $id): Registration
    {
        return $this->em->find(Registration::class, $id) ?? throw Api::notFound();
    }

    private function findSession(Uuid $id): Session
    {
        return $this->em->find(Session::class, $id) ?? throw Api::notFound();
    }
}

<?php

declare(strict_types=1);

namespace App\State\Registration;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Account\Email\EmailCanonicalizer;
use App\Account\UserDirectory;
use App\ApiResource\Common\Acknowledgement;
use App\ApiResource\Common\TokenInput;
use App\ApiResource\Registration\RecoverLinksInput;
use App\ApiResource\Registration\RegistrationByLink;
use App\ApiResource\Registration\UpdateRegistrationByLinkInput;
use App\Entity\Enum\RegistrationStatus;
use App\Entity\Enum\SignedLinkPurpose;
use App\Entity\Registration;
use App\Security\Demo\DemoMode;
use App\Security\RateLimit\RateLimitGuard;
use App\State\Event\Api;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Actions sans compte par lien signé (INS-03, INS-07, INS-10, SEC-13, SEC-17) : lire, confirmer,
 * modifier, annuler **cette** inscription ; redemander ses liens.
 *
 * @implements ProcessorInterface<mixed, RegistrationByLink|Acknowledgement>
 */
final readonly class RegistrationLinkProcessor implements ProcessorInterface
{
    /** E-mails par demande : plafond horaire d'une adresse non vérifiée (SEC-29). */
    private const int LINKS_PER_REQUEST = 3;

    public function __construct(
        private EntityManagerInterface $em,
        private RegistrationLinks $links,
        private RegistrationBook $book,
        private RegistrationView $view,
        private RegistrationMailer $mailer,
        private UserDirectory $users,
        private RateLimitGuard $rateLimit,
        private DemoMode $demo,
        private ClockInterface $clock,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): RegistrationByLink|Acknowledgement
    {
        if ($data instanceof RecoverLinksInput) {
            return $this->recover($data);
        }
        if ($data instanceof UpdateRegistrationByLinkInput) {
            [, $registration] = $this->links->open($data->token, SignedLinkPurpose::Manage);
            Api::transaction($this->em, function () use ($registration, $data): void {
                $this->book->update($registration, $data->name, $data->partySize, $data->companions);
            });

            return $this->view->byLink($registration, SignedLinkPurpose::Manage);
        }
        if (!$data instanceof TokenInput) {
            throw new \LogicException('Charge inattendue.');
        }

        switch (Api::operationId($operation)) {
            case 'viewRegistrationByLink':
                [$link, $registration] = $this->links->open($data->token, SignedLinkPurpose::Manage, SignedLinkPurpose::Confirm);

                return $this->view->byLink($registration, $link->purpose);
            case 'confirmRegistrationByLink':
                [$link, $registration] = $this->links->open($data->token, SignedLinkPurpose::Confirm);
                $token = Api::transaction($this->em, fn (): ?string => $this->book->confirm($link, $registration));
                $this->mailer->confirmed($registration, $token);

                return $this->view->byLink($registration, SignedLinkPurpose::Confirm);
            case 'cancelRegistrationByLink':
                [, $registration] = $this->links->open($data->token, SignedLinkPurpose::Manage);
                Api::transaction($this->em, function () use ($registration): void {
                    $this->book->cancelOwn($registration);
                });

                return $this->view->byLink($registration, SignedLinkPurpose::Manage);
            default:
                throw new \LogicException('Opération par lien inconnue.');
        }
    }

    /**
     * INS-10, SEC-29 : réponse identique que l'adresse soit connue ou non.
     */
    private function recover(RecoverLinksInput $input): Acknowledgement
    {
        $this->rateLimit->consume('public_form_ip', $this->rateLimit->clientKey());
        $email = EmailCanonicalizer::tryCanonicalize($input->email);
        if ((null !== $input->website && '' !== $input->website) || null === $email || !$this->demo->acceptsAddress($email)) {
            return new Acknowledgement(true);
        }

        $user = $this->users->findByEmail($email);
        if (null !== $user && $user->isActive()) {
            $registration = $this->upcoming('r.user = :person', $user, 1)[0] ?? null;
            if (null !== $registration) {
                $this->mailer->accountReminder($user, $registration->session);
            }
        }
        $demoLink = null;
        foreach ($this->upcoming('r.emailCanonical = :person', $email, self::LINKS_PER_REQUEST) as $registration) {
            $demoLink = $this->mailer->manageLink($registration, locale: $input->locale) ?? $demoLink;
        }

        return new Acknowledgement(true, $demoLink);
    }

    /**
     * @return list<Registration> confirmées, séance non terminée, chronologiques
     */
    private function upcoming(string $person, object|string $value, int $limit): array
    {
        /** @var list<Registration> $registrations */
        $registrations = $this->em->createQueryBuilder()
            ->select('r', 's')->from(Registration::class, 'r')->join('r.session', 's')
            ->where($person)->andWhere('r.status = :confirmed AND s.endsAt > :now')
            ->setParameter('person', $value)->setParameter('confirmed', RegistrationStatus::Confirmed)
            ->setParameter('now', $this->clock->now(), Types::DATETIMETZ_IMMUTABLE)
            ->orderBy('s.startsAt', 'ASC')->addOrderBy('r.id', 'ASC')->setMaxResults($limit)
            ->getQuery()->getResult();

        return $registrations;
    }
}

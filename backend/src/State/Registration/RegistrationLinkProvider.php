<?php

declare(strict_types=1);

namespace App\State\Registration;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Domain\Registration\RegistrationWindow;
use App\Entity\Enum\SignedLinkPurpose;
use App\State\Event\Api;
use App\State\Event\WriteTarget;
use Symfony\Component\Clock\ClockInterface;

/**
 * Confirmation par lien (SEC-02, SEC-25) : un lien valide dont la séance n'est plus ouverte répond
 * 404 **avant** la validation du corps. Les autres opérations par lien ne lisent rien d'avance.
 *
 * @implements ProviderInterface<WriteTarget>
 */
final readonly class RegistrationLinkProvider implements ProviderInterface
{
    public function __construct(private RegistrationLinks $links, private ClockInterface $clock)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?WriteTarget
    {
        $token = 'confirmRegistrationByLink' === Api::operationId($operation) ? Api::bodyField($context, 'token') : null;
        if (!\is_string($token) || \strlen($token) < 32 || \strlen($token) > 128) {
            // Absent ou mal formé : laissé à la validation.
            return null;
        }
        [, $registration] = $this->links->open($token, SignedLinkPurpose::Confirm);
        if (!RegistrationWindow::isOpen($registration->session, $this->clock->now())) {
            throw Api::notFound();
        }

        return new WriteTarget($registration->id->toRfc4122());
    }
}

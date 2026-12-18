<?php

declare(strict_types=1);

namespace App\State\Account;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Account\Invitation\InvitationManager;
use App\Account\Invitation\InvitationType;
use App\ApiResource\Account\PendingInvitation;
use App\Entity\Invitation;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Uuid;

/**
 * Le droit de voir les invitations d'un objet est celui que le type exige sur cet objet (voter du
 * domaine) ; sinon 404 (SEC-03).
 *
 * @implements ProviderInterface<PendingInvitation>
 */
final readonly class PendingInvitationProvider implements ProviderInterface
{
    public function __construct(
        private InvitationManager $invitations,
        private Security $security,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<PendingInvitation>|PendingInvitation|null
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array|PendingInvitation|null
    {
        if ('POST' === ($operation instanceof HttpOperation ? $operation->getMethod() : null)) {
            // SEC-02 : l'objet visé est dans le corps ; on l'y lit **avant** la désérialisation pour
            // qu'un compte sans droit reçoive 404 quelle que soit la validité du reste de la charge.
            $request = $context['request'] ?? null;
            $body = $request instanceof Request ? json_decode($request->getContent(), true) : null;
            if (\is_array($body) && \is_string($body['type'] ?? null) && \is_string($body['targetId'] ?? null)) {
                $this->authorizedTarget($body['type'], $body['targetId']);
            }

            return null;
        }

        if ($operation instanceof CollectionOperationInterface) {
            $request = $context['request'] ?? null;
            \assert($request instanceof Request);
            [, $target] = $this->authorizedTarget((string) $request->query->get('type'), (string) $request->query->get('targetId'));

            return array_map(self::view(...), $this->invitations->pendingForTarget((string) $request->query->get('type'), $target));
        }

        return self::view($this->authorizedInvitation($uriVariables['id'] ?? null));
    }

    /**
     * Type et objet cible, si le compte connecté a le droit d'en gérer les invitations ; sinon 404.
     *
     * @return array{InvitationType<object>, object}
     */
    public function authorizedTarget(string $typeCode, string $targetId): array
    {
        $type = $this->invitations->findType($typeCode);
        $target = null !== $type && Uuid::isValid($targetId) ? $type->findTarget(Uuid::fromString($targetId)) : null;
        if (null === $type || null === $target || !$this->security->isGranted($type->manageAttribute(), $target)) {
            throw new NotFoundHttpException('Not Found');
        }

        return [$type, $target];
    }

    public function authorizedInvitation(mixed $id): Invitation
    {
        $invitation = \is_string($id) && Uuid::isValid($id) ? $this->em->find(Invitation::class, Uuid::fromString($id)) : null;
        if (null === $invitation || !$invitation->isPending($this->clock->now())) {
            throw new NotFoundHttpException('Not Found');
        }
        $this->authorizedTarget($invitation->getType(), $invitation->getTargetId()->toRfc4122());

        return $invitation;
    }

    private static function view(Invitation $invitation): PendingInvitation
    {
        return new PendingInvitation(
            $invitation->getId()->toRfc4122(),
            $invitation->getType(),
            $invitation->getTargetId()->toRfc4122(),
            $invitation->getEmail(),
            $invitation->getCreatedAt(),
            $invitation->getExpiresAt(),
        );
    }
}

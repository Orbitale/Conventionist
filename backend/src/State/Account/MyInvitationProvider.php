<?php

declare(strict_types=1);

namespace App\State\Account;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Account\Invitation\InvitationManager;
use App\ApiResource\Account\MyInvitation;
use App\Entity\Invitation;
use App\Security\Session\CurrentSession;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Filtré à la source sur l'adresse du compte connecté (SEC-03).
 *
 * @implements ProviderInterface<MyInvitation>
 */
final readonly class MyInvitationProvider implements ProviderInterface
{
    public function __construct(private CurrentSession $current, private InvitationManager $invitations)
    {
    }

    /**
     * @return list<MyInvitation>|MyInvitation|null
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array|MyInvitation|null
    {
        if ('invitations_accept' === $operation->getName()) {
            // SEC-02 : le jeton est dans le corps ; il est lu **avant** la désérialisation pour que
            // le mauvais compte reçoive le même refus quelle que soit la validité de la charge.
            $request = $context['request'] ?? null;
            $body = $request instanceof Request ? json_decode($request->getContent(), true) : null;
            if (\is_array($body) && \is_string($body['token'] ?? null)) {
                $this->invitations->ensureAddressedTo($this->invitations->findByToken($body['token']), $this->current->requireUser());
            }

            return null;
        }

        $user = $this->current->user();
        $pending = null === $user ? [] : array_values(array_filter(
            $this->invitations->pendingForUser($user),
            fn (Invitation $i): bool => null !== $this->invitations->targetOf($i),
        ));

        if ($operation instanceof CollectionOperationInterface) {
            return array_map(self::view(...), $pending);
        }

        $id = $uriVariables['id'] ?? null;
        $found = array_find($pending, static fn (Invitation $i): bool => $i->getId()->toRfc4122() === $id);

        if (null === $found) {
            // Invitation d'une autre adresse, traitée ou inconnue : même 404, avant toute validation.
            throw new NotFoundHttpException('Not Found');
        }

        return self::view($found);
    }

    public static function view(Invitation $invitation): MyInvitation
    {
        return new MyInvitation($invitation->getId()->toRfc4122(), $invitation->getType(), $invitation->getTargetLabel(), $invitation->getExpiresAt());
    }
}

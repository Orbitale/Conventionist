<?php

declare(strict_types=1);

namespace App\State\Account;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\Account\MyAuthSession;
use App\Entity\AuthSession;
use App\Security\Session\CurrentSession;
use App\Security\Session\SessionManager;
use App\Security\Session\SessionPolicy;

/**
 * Filtré à la source sur le compte connecté (SEC-03) : la session d'un autre compte est introuvable.
 *
 * @implements ProviderInterface<MyAuthSession>
 */
final readonly class MyAuthSessionProvider implements ProviderInterface
{
    public function __construct(private CurrentSession $current, private SessionManager $sessions)
    {
    }

    /**
     * @return list<MyAuthSession>|MyAuthSession|null
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array|MyAuthSession|null
    {
        $user = $this->current->user();
        if (null === $user) {
            return $operation instanceof CollectionOperationInterface ? [] : null;
        }

        $views = array_map($this->view(...), $this->sessions->activeSessions($user));
        if ($operation instanceof CollectionOperationInterface) {
            return $views;
        }

        $id = $uriVariables['id'] ?? null;

        return array_find($views, static fn (MyAuthSession $s): bool => $s->id === $id);
    }

    private function view(AuthSession $session): MyAuthSession
    {
        return new MyAuthSession(
            $session->getId()->toRfc4122(),
            $session->getTransport()->value,
            $session->getDevice(),
            $session->getCreatedAt(),
            $session->getLastActiveAt(),
            SessionPolicy::expiresAt($session),
            $session === $this->current->session(),
        );
    }
}

<?php

declare(strict_types=1);

namespace App\State\Account;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Account\Invitation\InvitationManager;
use App\ApiResource\Account\Input\LinkTokenInput;
use App\ApiResource\Account\MyInvitation;
use App\Entity\Invitation;
use App\Security\Session\CurrentSession;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @implements ProcessorInterface<object, MyInvitation|null>
 */
final readonly class MyInvitationProcessor implements ProcessorInterface
{
    public function __construct(private CurrentSession $current, private InvitationManager $invitations)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ?MyInvitation
    {
        switch ($operation->getName()) {
            case 'invitations_preview':
                \assert($data instanceof LinkTokenInput);

                return MyInvitationProvider::view($this->invitations->findByToken($data->token));

            case 'invitations_accept':
                \assert($data instanceof LinkTokenInput);
                $this->invitations->accept($this->invitations->findByToken($data->token), $this->current->requireUser());

                return null;

            case 'me_invitations_accept':
                $this->invitations->accept($this->mine($uriVariables), $this->current->requireUser());

                return null;

            case 'me_invitations_decline':
                $this->invitations->decline($this->mine($uriVariables), $this->current->requireUser());

                return null;
        }

        throw new \LogicException(\sprintf('Opération non gérée : %s', (string) $operation->getName()));
    }

    /**
     * @param array<string, mixed> $uriVariables
     */
    private function mine(array $uriVariables): Invitation
    {
        $id = $uriVariables['id'] ?? null;
        foreach ($this->invitations->pendingForUser($this->current->requireUser()) as $invitation) {
            if ($invitation->getId()->toRfc4122() === $id) {
                return $invitation;
            }
        }

        throw new NotFoundHttpException('Not Found');
    }
}

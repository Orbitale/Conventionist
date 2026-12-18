<?php

declare(strict_types=1);

namespace App\State\Account;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Account\Email\EmailCanonicalizer;
use App\Account\Invitation\InvitationManager;
use App\Account\Invitation\InvitationType;
use App\ApiResource\Account\Input\InviteInput;
use App\Security\Http\ApiProblemException;
use App\Security\Http\DenialReason;
use App\Security\Http\Violations;
use App\Security\Session\CurrentSession;
use App\Security\Voter\AccountVoter;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * @implements ProcessorInterface<object, null>
 */
final readonly class PendingInvitationProcessor implements ProcessorInterface
{
    public function __construct(
        private PendingInvitationProvider $provider,
        private InvitationManager $invitations,
        private CurrentSession $current,
        private Security $security,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        if ($operation instanceof DeleteOperationInterface) {
            $invitation = $this->provider->authorizedInvitation($uriVariables['id'] ?? null);
            $type = $this->invitations->findType($invitation->getType());
            \assert(null !== $type);
            $this->requireRecentAuth($type);
            $this->invitations->revoke($invitation);

            return null;
        }

        \assert($data instanceof InviteInput);
        // Autorisation d'abord (404), validation ensuite (422) : SEC-02.
        [$type, $target] = $this->provider->authorizedTarget($data->type, $data->targetId);
        $this->requireRecentAuth($type);
        if (null === EmailCanonicalizer::tryCanonicalize($data->email)) {
            Violations::fail(['email' => 'email.invalid']);
        }

        $this->invitations->invite($this->current->requireUser(), $type->code(), $target, $data->email);

        return null;
    }

    /**
     * @param InvitationType<object> $type
     */
    private function requireRecentAuth(InvitationType $type): void
    {
        if ($type->requiresRecentAuth() && !$this->security->isGranted(AccountVoter::RECENT_AUTH)) {
            throw ApiProblemException::forbidden(DenialReason::REAUTHENTICATION_REQUIRED, 'Ressaisissez votre mot de passe.');
        }
    }
}

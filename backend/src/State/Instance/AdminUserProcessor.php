<?php

declare(strict_types=1);

namespace App\State\Instance;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Account\Admin\UserAdministration;
use App\Account\UserDirectory;
use App\ApiResource\Instance\AdminUserDetail;
use App\ApiResource\Instance\Input\GlobalRoleInput;
use App\ApiResource\Instance\Input\InviteUserInput;
use App\Entity\User;
use App\Security\Session\CurrentSession;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @implements ProcessorInterface<object, AdminUserDetail|null>
 */
final readonly class AdminUserProcessor implements ProcessorInterface
{
    public function __construct(
        private UserAdministration $administration,
        private UserDirectory $users,
        private CurrentSession $current,
        private AdminUserProvider $provider,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ?AdminUserDetail
    {
        $actor = $this->current->requireUser();
        $action = (string) $operation->getName();

        if ('instance_users_invite' === $action) {
            \assert($data instanceof InviteUserInput);
            $this->administration->invite($actor, $data->email, trim($data->displayName), 'admin' === $data->role ? 'admin' : 'none', $data->locale);

            return null;
        }

        $id = $uriVariables['id'] ?? null;
        $target = \is_string($id) ? $this->users->find($id) : null;
        if (null === $target || $target->isDeleted()) {
            throw new NotFoundHttpException('Not Found');
        }

        match ($action) {
            'instance_users_grant_role' => $this->administration->grantRole($actor, $target, $this->role($data)),
            'instance_users_revoke_role' => $this->administration->revokeRole($actor, $target, $this->role($data)),
            'instance_users_resend_verification' => $this->administration->resendVerification($actor, $target),
            'instance_users_force_password_reset' => $this->administration->forcePasswordReset($actor, $target),
            'instance_users_disable' => $this->administration->disable($actor, $target),
            'instance_users_enable' => $this->administration->enable($actor, $target),
            'instance_users_revoke_sessions' => $this->administration->revokeSessions($actor, $target),
            default => throw new \LogicException(\sprintf('Opération inattendue : %s', $action)),
        };

        return $this->provider->detail($target);
    }

    private function role(mixed $data): string
    {
        \assert($data instanceof GlobalRoleInput);
        \assert(\in_array($data->role, User::STORED_ROLES, true));

        return $data->role;
    }
}

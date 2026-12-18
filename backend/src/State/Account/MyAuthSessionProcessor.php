<?php

declare(strict_types=1);

namespace App\State\Account;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\Account\MyAuthSession;
use App\Security\Audit\AuditLogger;
use App\Security\Demo\DemoMode;
use App\Security\Http\ApiProblemException;
use App\Security\Http\DenialReason;
use App\Security\Session\CurrentSession;
use App\Security\Session\SessionManager;

/**
 * @implements ProcessorInterface<object, null>
 */
final readonly class MyAuthSessionProcessor implements ProcessorInterface
{
    public function __construct(private CurrentSession $current, private SessionManager $sessions, private AuditLogger $audit, private DemoMode $demo)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        $user = $this->current->requireUser();

        if ('me_sessions_revoke_others' === $operation->getName()) {
            $this->sessions->revokeAll($user, $this->current->requireSession());
            $this->audit->log('account.sessions_revoked', $user);

            return null;
        }

        \assert($data instanceof MyAuthSession);
        foreach ($this->sessions->activeSessions($user) as $session) {
            if ($session->getId()->toRfc4122() === $data->id) {
                if ($this->demo->locks($user) && $session !== $this->current->requireSession()) {
                    // DEMO-03 : le compte est partagé, les autres sessions sont celles d'autres visiteurs.
                    throw ApiProblemException::forbidden(DenialReason::DEMO_LOCKED, 'Un compte de démonstration ne déconnecte que sa propre session.');
                }
                $this->sessions->revoke($session);
            }
        }

        return null;
    }
}

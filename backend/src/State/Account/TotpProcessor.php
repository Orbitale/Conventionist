<?php

declare(strict_types=1);

namespace App\State\Account;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Account\Instance\InstanceSettingsStore;
use App\Account\Mail\MailTemplate;
use App\Account\Mail\TransactionalMailer;
use App\Account\Totp\TotpManager;
use App\ApiResource\Account\Input\TotpCodeInput;
use App\ApiResource\Account\Totp;
use App\Security\Audit\AuditLogger;
use App\Security\Http\ApiProblemException;
use App\Security\RateLimit\RateLimitGuard;
use App\Security\Session\CurrentSession;

/**
 * @implements ProcessorInterface<object, Totp|null>
 */
final readonly class TotpProcessor implements ProcessorInterface
{
    public function __construct(
        private CurrentSession $current,
        private TotpManager $totp,
        private InstanceSettingsStore $settings,
        private TransactionalMailer $mailer,
        private RateLimitGuard $rateLimit,
        private AuditLogger $audit,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ?Totp
    {
        $user = $this->current->requireUser();

        switch ($operation->getName()) {
            case 'me_totp_setup':
                if ($this->totp->isEnabled($user)) {
                    throw ApiProblemException::conflict('totp_already_enabled', 'Le second facteur est déjà actif.');
                }
                $setup = $this->totp->begin($user, $this->settings->current()->getName());

                return new Totp($setup['secret'], $setup['uri'], []);

            case 'me_totp_enable':
                \assert($data instanceof TotpCodeInput);
                if ($this->totp->isEnabled($user)) {
                    throw ApiProblemException::conflict('totp_already_enabled', 'Le second facteur est déjà actif.');
                }
                // Essais de code limités comme la connexion (SEC-26).
                $pairKey = hash('sha256', $user->getEmail().'|'.$this->rateLimit->clientKey());
                $this->rateLimit->ensureAvailable('login_account_ip', $pairKey);
                $codes = $this->totp->enable($user, $data->code);
                if (null === $codes) {
                    $this->rateLimit->tryConsume('login_account_ip', $pairKey);
                    throw new ApiProblemException(422, 'invalid_totp', 'Code incorrect.', ['violations' => [['propertyPath' => 'code', 'code' => 'invalid_totp', 'message' => 'invalid_totp']]]);
                }
                $this->audit->log('account.totp_enabled', $user);
                $this->mailer->toAccount($user, new MailTemplate('totp_enabled'));

                return new Totp(null, null, $codes);

            case 'me_totp_disable':
                if ($user->isSuperAdmin()) {
                    throw ApiProblemException::conflict('totp_required_for_role', 'Le second facteur est obligatoire pour un super-administrateur.');
                }
                if ($this->totp->isEnabled($user)) {
                    $this->totp->disable($user);
                    $this->audit->log('account.totp_disabled', $user);
                    $this->mailer->toAccount($user, new MailTemplate('totp_disabled'));
                }

                return null;
        }

        throw new \LogicException(\sprintf('Opération non gérée : %s', (string) $operation->getName()));
    }
}

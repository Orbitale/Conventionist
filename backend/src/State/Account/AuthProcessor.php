<?php

declare(strict_types=1);

namespace App\State\Account;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Account\Admin\UserAdministration;
use App\Account\Login\LoginService;
use App\Account\Mail\EmailBlockList;
use App\Account\Password\PasswordManager;
use App\Account\Profile\EmailChange;
use App\Account\Registration\AccountRegistration;
use App\Account\Session\Transport;
use App\ApiResource\Account\Input\EmailInput;
use App\ApiResource\Account\Input\LinkTokenInput;
use App\ApiResource\Account\Input\LoginInput;
use App\ApiResource\Account\Input\PasswordConfirmationInput;
use App\ApiResource\Account\Input\RegisterInput;
use App\ApiResource\Account\Input\ResetPasswordInput;
use App\ApiResource\Account\Input\SessionFingerprintInput;
use App\ApiResource\Account\Input\VerifyEmailInput;
use App\ApiResource\Account\Login;
use App\Security\Http\ApiProblemException;
use App\Security\Http\ClientRequestGuard;
use App\Security\RateLimit\RateLimitGuard;
use App\Security\Session\SessionCookie;
use App\Security\Session\SessionManager;
use App\Security\Session\SessionPolicy;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * @implements ProcessorInterface<object, Login|null>
 */
final readonly class AuthProcessor implements ProcessorInterface
{
    private const string COOKIE_ATTRIBUTE = '_conventionist_set_cookie';

    public function __construct(
        private RequestStack $requests,
        private AccountRegistration $registration,
        private LoginService $login,
        private PasswordManager $passwords,
        private EmailChange $emailChange,
        private UserAdministration $administration,
        private EmailBlockList $blockList,
        private RateLimitGuard $rateLimit,
        private SessionManager $sessions,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ?Login
    {
        $request = $this->requests->getMainRequest() ?? throw new \LogicException('Hors requête.');

        switch ($operation->getName()) {
            case 'auth_register':
                \assert($data instanceof RegisterInput);
                $this->registration->register(trim($data->displayName), $data->email, $data->password, $data->locale, $data->invitationToken);

                return null;

            case 'auth_verify_email':
                \assert($data instanceof VerifyEmailInput);
                $this->registration->verify($data->token, $data->password);

                return null;

            case 'auth_resend_verification':
                \assert($data instanceof EmailInput);
                $this->registration->resendVerification($data->email);

                return null;

            case 'auth_login':
                \assert($data instanceof LoginInput);

                return $this->doLogin($data, $request);

            case 'auth_logout':
                $this->login->logout();
                if ($request->cookies->has(SessionCookie::NAME)) {
                    $request->attributes->set(self::COOKIE_ATTRIBUTE, SessionCookie::clear());
                }

                return null;

            case 'auth_revoke_session':
                \assert($data instanceof SessionFingerprintInput);
                $this->rateLimit->consume('public_form_ip', $this->rateLimit->clientKey());
                $this->sessions->revokeByTokenHash($data->tokenHash);

                return null;

            case 'auth_reauthenticate':
                \assert($data instanceof PasswordConfirmationInput);
                $this->login->reauthenticate($data->password, $data->totpCode);

                return null;

            case 'auth_forgot_password':
                \assert($data instanceof EmailInput);
                $this->passwords->requestReset($data->email);

                return null;

            case 'auth_reset_password':
                \assert($data instanceof ResetPasswordInput);
                $this->passwords->reset($data->token, $data->password);

                return null;

            case 'auth_accept_account_invitation':
                \assert($data instanceof ResetPasswordInput);
                $this->administration->acceptInvitation($data->token, $data->password);

                return null;

            case 'auth_confirm_email_change':
                \assert($data instanceof LinkTokenInput);
                $this->emailChange->confirm($data->token);

                return null;

            case 'auth_cancel_email_change':
                \assert($data instanceof LinkTokenInput);
                $this->emailChange->cancel($data->token);

                return null;

            case 'email_block':
                \assert($data instanceof LinkTokenInput);
                $this->rateLimit->ensureAvailable('invalid_link_token_ip', $this->rateLimit->clientKey());
                if (!$this->blockList->blockByToken($data->token)) {
                    $this->rateLimit->tryConsume('invalid_link_token_ip', $this->rateLimit->clientKey());
                    throw ApiProblemException::badRequest('invalid_token', 'Lien invalide.');
                }

                return null;
        }

        throw new \LogicException(\sprintf('Opération non gérée : %s', (string) $operation->getName()));
    }

    /**
     * Pose le cookie de session (connexion par le site) ou l'efface (déconnexion).
     */
    #[AsEventListener]
    public function onResponse(ResponseEvent $event): void
    {
        $cookie = $event->getRequest()->attributes->get(self::COOKIE_ATTRIBUTE);
        if ($cookie instanceof Cookie) {
            $event->getResponse()->headers->setCookie($cookie);
        }
    }

    private function doLogin(LoginInput $input, Request $request): Login
    {
        if ($request->cookies->has(SessionCookie::NAME) || $request->headers->has('Authorization')) {
            throw ApiProblemException::conflict('already_authenticated', 'Déconnectez-vous avant de vous connecter à un autre compte.');
        }

        $transport = $request->attributes->get(ClientRequestGuard::TRANSPORT_ATTRIBUTE);
        \assert($transport instanceof Transport);

        [$session, $token] = $this->login->login($input->email, $input->password, $input->totpCode, $transport, (string) $request->headers->get('User-Agent'));

        $user = $session->getUser();
        $expiresAt = $session->getCreatedAt()->modify('+'.SessionPolicy::absoluteSeconds($user, $transport).' seconds');

        if (Transport::Web === $transport) {
            // Jamais lisible par le JavaScript : le jeton ne figure pas dans le corps (SEC-11).
            $request->attributes->set(self::COOKIE_ATTRIBUTE, SessionCookie::create($token, $expiresAt));

            return new Login(null, $expiresAt, $user->getId()->toRfc4122());
        }

        return new Login($token, $expiresAt, $user->getId()->toRfc4122());
    }
}

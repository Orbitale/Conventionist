<?php

declare(strict_types=1);

namespace App\Account\Mail;

use App\Account\Instance\InstanceSettingsStore;
use App\Account\UserDirectory;
use App\ApiResource\Common\Rules;
use App\Entity\User;
use App\Security\Audit\AuditLogger;
use App\Security\Demo\DemoMode;
use App\Security\RateLimit\RateLimitGuard;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Service unique d'envoi des e-mails transactionnels (FS §4.14), en texte brut, traduits FR / EN.
 *
 *  - `toAccount()` : à l'adresse **stockée** d'un compte, dans sa langue (SEC-23). Un compte non
 *    vérifié est traité comme une adresse non vérifiée.
 *  - `toUnverifiedAddress()` : à une adresse dont la possession n'est pas prouvée (SEC-29) — aucun
 *    texte saisi par un tiers (seuls des noms d'objets, tronqués à 80 caractères), 3 e-mails par
 *    heure et 10 par jour par adresse, plafond par instance avec alerte aux super-administrateurs,
 *    lien « ne plus recevoir d'e-mail », liste de blocage.
 *
 * Un message = un destinataire. En mode démonstration, rien n'est envoyé (SEC-19).
 */
final readonly class TransactionalMailer
{
    private const string COMMON_DOMAIN = 'emails_account';

    public function __construct(
        private MailerInterface $mailer,
        private TranslatorInterface $translator,
        private InstanceSettingsStore $settings,
        private SiteLinks $links,
        private EmailBlockList $blockList,
        private RateLimitGuard $rateLimit,
        private DemoMode $demo,
        private AuditLogger $audit,
        private UserDirectory $users,
    ) {
    }

    public function toAccount(User $user, MailTemplate $template): MailOutcome
    {
        if (!$user->isVerified()) {
            return $this->toUnverifiedAddress($user->getEmail(), $user->getLocale(), $template);
        }
        if ($user->isDeleted()) {
            return new MailOutcome(MailOutcome::BLOCKED);
        }

        return $this->deliver($user->getEmail(), $this->settings->normalizeLocale($user->getLocale()), $template, false);
    }

    /**
     * @param string $canonicalEmail adresse sous forme canonique (SEC-23)
     */
    public function toUnverifiedAddress(string $canonicalEmail, ?string $locale, MailTemplate $template): MailOutcome
    {
        foreach (array_keys($template->parameters) as $name) {
            if (!\in_array($name, MailTemplate::UNVERIFIED_PARAMETERS, true)) {
                throw new \LogicException(\sprintf('SEC-29 : le paramètre « %s » n\'est pas admis dans un e-mail vers une adresse non vérifiée (seulement : %s).', $name, implode(', ', MailTemplate::UNVERIFIED_PARAMETERS)));
            }
        }

        if ($this->demo->isEnabled()) {
            return new MailOutcome(MailOutcome::DEMO, $template->link);
        }
        if ($this->blockList->isBlocked($canonicalEmail)) {
            return new MailOutcome(MailOutcome::BLOCKED);
        }

        $key = $this->blockList->hash($canonicalEmail);
        if (!$this->rateLimit->tryConsume('unverified_email_hourly', $key) || !$this->rateLimit->tryConsume('unverified_email_daily', $key)) {
            $this->audit->logFailure('mail.address_cap_reached');

            return new MailOutcome(MailOutcome::RATE_LIMITED);
        }
        if (!$this->rateLimit->tryConsume('unverified_email_instance', 'instance')) {
            $this->alertInstanceCapReached();

            return new MailOutcome(MailOutcome::RATE_LIMITED);
        }

        return $this->deliver($canonicalEmail, $this->settings->normalizeLocale($locale), $template, true);
    }

    /**
     * Nom d'objet présentable dans un e-mail : une ligne, 80 caractères au plus (SEC-29).
     */
    public static function objectName(string $name): string
    {
        $clean = trim((string) preg_replace(Rules::NAME_CONTROL, ' ', $name));

        return mb_strlen($clean) > 80 ? mb_substr($clean, 0, 79).'…' : $clean;
    }

    private function deliver(string $address, string $locale, MailTemplate $template, bool $unverified): MailOutcome
    {
        if ($this->demo->isEnabled()) {
            return new MailOutcome(MailOutcome::DEMO, $template->link);
        }

        $settings = $this->settings->current();
        $parameters = ['%instance%' => $settings->getName()];
        foreach ($template->parameters as $name => $value) {
            $parameters['%'.$name.'%'] = self::objectName($value);
        }

        $subject = $this->translator->trans($template->key.'.subject', $parameters, $template->domain, $locale);
        $lines = [trim($this->translator->trans($template->key.'.body', $parameters, $template->domain, $locale))];
        if (null !== $template->link) {
            $lines[] = $this->translator->trans($template->key.'.action', $parameters, $template->domain, $locale)."\n".$template->link;
        }
        $lines[] = '-- ';
        $lines[] = $this->translator->trans('common.footer', $parameters + ['%host%' => $this->links->host()], self::COMMON_DOMAIN, $locale);
        if ($unverified) {
            $lines[] = $this->translator->trans('common.unsubscribe', $parameters, self::COMMON_DOMAIN, $locale)."\n"
                .$this->links->page($locale, SiteLinks::UNSUBSCRIBE, $this->blockList->unsubscribeToken($address));
        }

        $email = (new Email())
            ->from(new Address('no-reply@'.$this->links->host(), self::objectName($settings->getName())))
            ->to($address)
            ->subject(self::objectName($subject))
            ->text(implode("\n\n", $lines)."\n");
        if (null !== $settings->getContactEmail()) {
            $email->replyTo($settings->getContactEmail());
        }

        $this->mailer->send($email);

        return new MailOutcome(MailOutcome::SENT);
    }

    /**
     * Plafond horaire de l'instance atteint : une alerte par heure aux super-administrateurs.
     */
    private function alertInstanceCapReached(): void
    {
        $this->audit->logFailure('mail.instance_cap_reached');
        if (!$this->rateLimit->tryConsume('manager_digest_event', 'instance-mail-cap-alert')) {
            return;
        }
        foreach ($this->users->activeSuperAdmins() as $admin) {
            $this->deliver($admin->getEmail(), $this->settings->normalizeLocale($admin->getLocale()), new MailTemplate('instance_mail_cap'), false);
        }
    }
}

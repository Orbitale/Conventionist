<?php

declare(strict_types=1);

namespace App\Account\Mail;

/**
 * Résultat d'un envoi. L'appelant ne doit jamais faire dépendre sa **réponse** de `sent`
 * (réponses identiques, SEC-04). `demoLink` n'est renseigné qu'en mode démonstration, où aucun
 * e-mail ne part : le lien est renvoyé à la seule session qui a soumis le formulaire (SEC-19).
 */
final readonly class MailOutcome
{
    public const string SENT = 'sent';
    public const string DEMO = 'demo';
    public const string BLOCKED = 'blocked';
    public const string RATE_LIMITED = 'rate_limited';

    public function __construct(public string $status, #[\SensitiveParameter] public ?string $demoLink = null)
    {
    }

    public function sent(): bool
    {
        return self::SENT === $this->status;
    }
}

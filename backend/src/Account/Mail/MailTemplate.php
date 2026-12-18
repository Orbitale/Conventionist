<?php

declare(strict_types=1);

namespace App\Account\Mail;

/**
 * Un e-mail transactionnel : clé de traduction, paramètres, lien d'action.
 *
 * Traductions dans `translations/<domaine>.{fr,en}.yaml` (un fichier par chantier :
 * `emails_account`, `emails_event`…) sous `<clé>.subject`, `<clé>.body` et, s'il y a un lien,
 * `<clé>.action`. Les paramètres s'écrivent `%nom%` dans le texte ; `%instance%` est toujours
 * disponible.
 */
final readonly class MailTemplate
{
    /** Seuls paramètres admis vers une adresse non vérifiée (SEC-29) : des noms d'objets. */
    public const array UNVERIFIED_PARAMETERS = ['object', 'event', 'session'];

    /**
     * @param array<string, string> $parameters
     */
    public function __construct(
        public string $key,
        public array $parameters = [],
        #[\SensitiveParameter]
        public ?string $link = null,
        public string $domain = 'emails_account',
    ) {
    }
}

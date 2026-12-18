<?php

declare(strict_types=1);

namespace App\Tests\Security\Matrix;

/**
 * Acteurs de référence de la matrice de droits (docs/SECURITY.md §3) : liste fermée. Chaque case
 * (opération × état) d'un fichier de matrice doit dire ce qui arrive à **chacun** d'eux.
 *
 * Les groupes (`@…`) sont des abréviations explicites, à utiliser dans les fichiers de matrice ;
 * il n'existe pas de joker « tous les autres ».
 */
final class Actor
{
    // Sans session valide.
    public const string ANON = 'ANON';
    public const string LINK_VALID = 'LINK_VALID';         // anonyme porteur d'un lien signé valide
    public const string LINK_OTHER = 'LINK_OTHER';         // … d'un lien d'un autre objet
    public const string LINK_EXPIRED = 'LINK_EXPIRED';     // … d'un lien expiré ou révoqué
    public const string UNVERIFIED = 'UNVERIFIED';         // compte à l'e-mail non vérifié
    public const string DISABLED = 'DISABLED';             // compte désactivé, jeton émis avant
    public const string REVOKED = 'REVOKED';               // session révoquée

    // Comptes sans rôle contextuel sur l'association A.
    public const string USER = 'USER';                     // compte quelconque
    public const string AD = 'AD';                         // administrateur sans lien
    public const string SA = 'SA';                         // super-administrateur avec TOTP
    public const string SA_NO_TOTP = 'SA_NO_TOTP';         // super-administrateur sans TOTP
    public const string FORMER_MANAGER = 'FORMER_MANAGER'; // ancien gestionnaire retiré, session encore ouverte

    // Lieux et évènements.
    public const string AD_GL = 'AD_GL';                   // AD à la fois GL du lieu A, et non GE
    public const string GL = 'GL';                         // gestionnaire du lieu A
    public const string GL_OTHER = 'GL_OTHER';             // gestionnaire du lieu B
    public const string ORGANIZER = 'ORGANIZER';           // organisateur autorisé du lieu A
    public const string GE = 'GE';                         // gestionnaire de l'évènement A
    public const string GE_OTHER = 'GE_OTHER';             // gestionnaire d'un autre évènement du lieu A
    public const string GE_OTHER_VENUE = 'GE_OTHER_VENUE'; // gestionnaire de l'évènement B (lieu B)

    // Bénévolat.
    public const string RE = 'RE';                         // responsable de l'équipe A
    public const string RE_OTHER = 'RE_OTHER';             // responsable d'une autre équipe
    public const string RE_VOLUNTEER = 'RE_VOLUNTEER';     // responsable lui-même bénévole
    public const string BE_ASSIGNED = 'BE_ASSIGNED';       // bénévole accepté, affecté à l'équipe A
    public const string BE_UNASSIGNED = 'BE_UNASSIGNED';   // bénévole accepté, non affecté
    public const string BE_PENDING = 'BE_PENDING';         // candidature en attente
    public const string BE_DECLINED = 'BE_DECLINED';       // candidature refusée
    public const string BE_OTHER_EVENT = 'BE_OTHER_EVENT'; // bénévole de l'évènement B

    // Activités.
    public const string AN = 'AN';                         // animateur de l'activité A (séance placée)
    public const string AN_PENDING = 'AN_PENDING';         // animateur, proposition en attente ou refusée
    public const string CO_HOST = 'CO_HOST';               // co-animateur validé
    public const string CO_HOST_PENDING = 'CO_HOST_PENDING'; // co-animateur invité, non accepté ou non validé
    public const string AN_OTHER = 'AN_OTHER';             // animateur d'une autre activité

    // Inscriptions.
    public const string PA_OWNER = 'PA_OWNER';             // participant propriétaire de l'inscription
    public const string PA_OTHER = 'PA_OTHER';             // participant tiers

    /** Acteurs qui n'ont aucune session valide : toute opération authentifiée leur répond 401. */
    public const array UNAUTHENTICATED = [
        self::ANON, self::LINK_VALID, self::LINK_OTHER, self::LINK_EXPIRED, self::UNVERIFIED, self::DISABLED, self::REVOKED,
    ];

    /** Comptes actifs porteurs d'une session valide, hors super-administrateurs. */
    public const array MEMBERS = [
        self::USER, self::AD, self::FORMER_MANAGER,
        self::AD_GL, self::GL, self::GL_OTHER, self::ORGANIZER, self::GE, self::GE_OTHER, self::GE_OTHER_VENUE,
        self::RE, self::RE_OTHER, self::RE_VOLUNTEER, self::BE_ASSIGNED, self::BE_UNASSIGNED, self::BE_PENDING, self::BE_DECLINED, self::BE_OTHER_EVENT,
        self::AN, self::AN_PENDING, self::CO_HOST, self::CO_HOST_PENDING, self::AN_OTHER,
        self::PA_OWNER, self::PA_OTHER,
    ];

    /** Sans jeton de session du tout : anonymes, avec ou sans lien signé. */
    public const array ANONYMOUS = [self::ANON, self::LINK_VALID, self::LINK_OTHER, self::LINK_EXPIRED];

    /** Porteurs d'un jeton qui n'ouvre plus de session : 401 partout, y compris sur une opération publique. */
    public const array INVALID_SESSION = [self::UNVERIFIED, self::DISABLED, self::REVOKED];

    public const array GROUPS = [
        '@anonymous' => self::ANONYMOUS,
        '@invalid_session' => self::INVALID_SESSION,
        '@unauthenticated' => self::UNAUTHENTICATED,
        // Opération publique : tout le monde sauf les porteurs d'un jeton invalide.
        '@public' => [...self::ANONYMOUS, ...self::MEMBERS, self::SA, self::SA_NO_TOTP],
        '@members' => self::MEMBERS,
        // Tous les comptes actifs avec session : membres et super-administrateurs.
        '@authenticated' => [...self::MEMBERS, self::SA, self::SA_NO_TOTP],
        '@everyone' => [...self::UNAUTHENTICATED, ...self::MEMBERS, self::SA, self::SA_NO_TOTP],
    ];

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return self::GROUPS['@everyone'];
    }

    /**
     * Rôles globaux du compte de chaque acteur.
     *
     * @return list<string>
     */
    public static function globalRoles(string $actor): array
    {
        return match ($actor) {
            self::AD, self::AD_GL => ['ROLE_ADMIN'],
            self::SA, self::SA_NO_TOTP => ['ROLE_SUPER_ADMIN'],
            default => [],
        };
    }

    /**
     * Développe une liste d'acteurs et de groupes.
     *
     * @param list<string> $names
     *
     * @return list<string>
     */
    public static function expand(array $names): array
    {
        $actors = [];
        foreach ($names as $name) {
            if (isset(self::GROUPS[$name])) {
                array_push($actors, ...self::GROUPS[$name]);
            } elseif (str_starts_with($name, '-')) {
                // « -SA » retire un acteur du groupe qui précède dans la même liste.
                $actors = array_values(array_diff($actors, [substr($name, 1)]));
            } elseif (\in_array($name, self::all(), true)) {
                $actors[] = $name;
            } else {
                throw new \InvalidArgumentException(\sprintf('Acteur ou groupe inconnu : « %s ».', $name));
            }
        }

        return $actors;
    }
}

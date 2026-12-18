<?php

declare(strict_types=1);

namespace App\ApiResource\Common;

/**
 * Motifs et listes partagés par les contraintes de validation des DTO d'entrée (FS RT-02, RT-08 ;
 * SECURITY annexe A).
 */
final class Rules
{
    /** Contrôles (sauts de ligne compris), séparateurs de ligne, marques et isolats de direction. */
    private const string CONTROL = '[\p{Cc}\x{061C}\x{200E}\x{200F}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]';

    /**
     * Ce qu'une messagerie rend cliquable : schéma, `www.`, `domaine/chemin`, `domaine:port`, adresse
     * IP suivie d'un chemin, et un domaine seul s'il finit par une extension courante. Un point ne
     * suffit pas : « Dr. Martin », « St.Louis », « A.R.T. » ou « 1.5 h » sont des noms.
     */
    private const string URL = '\b[a-z][a-z0-9+.-]*:\/\/|\bmailto:|\bwww\.|[\p{L}\p{N}-]+\.\p{L}{2,}(?::\d+|\/)|\b\d{1,3}(?:\.\d{1,3}){3}(?::\d+|\/)'
        .'|[\p{L}\p{N}-]{2,}\.(?:com|net|org|info|biz|fr|eu|io|app|dev|xyz|top|shop|site|online|club|link|click)(?![\p{L}\p{N}-])';

    public const string NAME_CONTROL = '/'.self::CONTROL.'/u';
    public const string NAME_URL = '/'.self::URL.'/iu';

    /**
     * Interdits dans un nom (RT-02, SEC-29). Seul motif du code : les contraintes des DTO, les
     * accompagnants, les listes de badges et `PlainNameValidator` s'en servent.
     */
    public const string NAME_FORBIDDEN = '/'.self::CONTROL.'|'.self::URL.'/iu';

    /** Heure locale `HH:MM`. */
    public const string TIME = '/^(?:[01]\d|2[0-3]):[0-5]\d$/';

    /** Couleur `#RRGGBB`. */
    public const string COLOR = '/^#[0-9a-fA-F]{6}$/';

    /** Identifiant d'URL. */
    public const string SLUG = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    public const string PHONE = '/^\+?[0-9 ().\-]{4,30}$/';

    /** Langues de l'interface (FS PUB-11). */
    public const array LOCALES = ['fr', 'en'];
}

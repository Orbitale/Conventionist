<?php

declare(strict_types=1);

namespace App\DataFixtures;

/**
 * Comptes de démonstration (DEMO-02) : un par rôle hors super-administrateur. Leur mot de passe
 * est public par conception — il est affiché sur la page de connexion de l'instance de
 * démonstration — et ces comptes n'existent que dans les données d'exemple.
 */
final class DemoAccounts
{
    public const string PASSWORD = 'demonstration';

    /** Code de rôle (FS §3.1) => [adresse, nom affiché]. */
    public const array ACCOUNTS = [
        'AD' => ['admin@demo.invalid', 'Alix Administratrice'],
        'GL' => ['lieu@demo.invalid', 'Gaël Gestionnaire de lieu'],
        'GE' => ['evenement@demo.invalid', 'Gwen Gestionnaire d\'évènement'],
        'RE' => ['responsable@demo.invalid', 'Rémi Responsable d\'équipe'],
        'AN' => ['animateur@demo.invalid', 'Anouk Animatrice'],
        'BE' => ['benevole@demo.invalid', 'Bastien Bénévole'],
        'PA' => ['participant@demo.invalid', 'Paola Participante'],
    ];

    /** Super-administrateur local des données d'exemple : jamais créé en mode démonstration. */
    public const string LOCAL_SUPER_ADMIN = 'superadmin@demo.invalid';
    /** Secret TOTP du super-administrateur local (développement seulement). */
    public const string LOCAL_SUPER_ADMIN_TOTP_SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    public static function email(string $role): string
    {
        return self::ACCOUNTS[$role][0] ?? throw new \InvalidArgumentException(\sprintf('Rôle de démonstration inconnu : %s', $role));
    }
}

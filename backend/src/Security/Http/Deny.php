<?php

declare(strict_types=1);

namespace App\Security\Http;

/**
 * Choix 403 / 404 d'une opération (SEC-03). Une opération dont l'existence même de l'objet est
 * confidentielle déclare `extraProperties: Deny::AS_NOT_FOUND` : pour un compte connecté, tout
 * refus d'accès y devient un 404. Un anonyme reçoit 401 (la réponse ne dépend pas de l'objet) ; une
 * opération publique sur un objet confidentiel (évènement en brouillon) répond 404 par son provider.
 */
final class Deny
{
    public const string KEY = 'conventionist_deny_status';
    public const array AS_NOT_FOUND = [self::KEY => 404];
    /** Attribut de requête posé par un voter dont le sujet n'existe pas : le refus devient un 404. */
    public const string SUBJECT_MISSING = '_conventionist_subject_missing';
}

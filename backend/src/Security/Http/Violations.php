<?php

declare(strict_types=1);

namespace App\Security\Http;

/**
 * Erreur de validation levée par un processor (règle qui dépend de l'objet chargé, ou validation
 * faite après l'autorisation, SEC-02) : 422 avec la liste des violations, au même format que la
 * validation automatique des DTO (chemin de champ, code stable).
 */
final class Violations
{
    /**
     * @param array<string, string> $codesByProperty chemin de champ => code stable
     */
    public static function fail(array $codesByProperty): never
    {
        $violations = [];
        foreach ($codesByProperty as $property => $code) {
            $violations[] = ['propertyPath' => $property, 'message' => $code, 'code' => $code];
        }

        throw new ApiProblemException(422, 'validation_failed', 'Données invalides.', ['violations' => $violations]);
    }
}

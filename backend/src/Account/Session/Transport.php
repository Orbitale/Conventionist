<?php

declare(strict_types=1);

namespace App\Account\Session;

/**
 * Transport d'une session (SEC-11, SEC-13) : cookie `__Host-conventionist` (site) ou
 * `Authorization: Bearer` (application). Valeur de l'en-tête `X-Conventionist-Client`.
 */
enum Transport: string
{
    case Web = 'web';
    case App = 'app';
}

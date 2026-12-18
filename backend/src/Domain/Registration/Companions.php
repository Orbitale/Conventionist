<?php

declare(strict_types=1);

namespace App\Domain\Registration;

use App\ApiResource\Common\Rules;

/**
 * Noms des accompagnants, facultatifs (INS-01) : lignes vides ignorées, mêmes interdits que tout
 * nom (RT-02), et pas plus d'accompagnants que de places hors titulaire.
 */
final class Companions
{
    /**
     * @param array<mixed> $names
     *
     * @return list<string>
     */
    public static function clean(array $names): array
    {
        $clean = [];
        foreach ($names as $name) {
            $name = \is_string($name) ? trim($name) : '';
            if ('' !== $name) {
                $clean[] = $name;
            }
        }

        return $clean;
    }

    /**
     * @param list<string> $names noms nettoyés
     *
     * @return string|null code d'erreur stable, nul si la liste convient
     */
    public static function error(array $names, int $partySize): ?string
    {
        if (\count($names) > $partySize - 1) {
            return 'companions.too_many';
        }

        return array_any($names, static fn (string $name): bool => 1 === preg_match(Rules::NAME_FORBIDDEN, $name)) ? 'name.forbidden' : null;
    }
}

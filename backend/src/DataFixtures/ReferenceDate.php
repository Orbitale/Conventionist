<?php

declare(strict_types=1);

namespace App\DataFixtures;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Date de référence des données d'exemple : toutes les dates des fixtures s'expriment
 * **relativement** à elle, pour qu'un jeu chargé aujourd'hui ou rejoué pour un test soit le même.
 *
 *     make fixtures REFERENCE_DATE=2027-03-20
 *     FIXTURES_REFERENCE_DATE=2027-03-20 bin/console doctrine:fixtures:load
 *     bin/console doctrine:fixtures:load --reference-date=2027-03-20
 *
 * Sans valeur : aujourd'hui à minuit UTC. Dans une fixture :
 *
 *     $starts = $this->referenceDate->at('+30 days 14:00', 'Europe/Paris');
 */
final class ReferenceDate
{
    private ?\DateTimeImmutable $date = null;

    public function __construct(
        #[Autowire(env: 'default::FIXTURES_REFERENCE_DATE')]
        private readonly ?string $configured = null,
    ) {
    }

    /**
     * Fixe la date (option `--reference-date`, tests).
     */
    public function set(string $date): void
    {
        $this->date = self::parse($date);
    }

    public function get(): \DateTimeImmutable
    {
        return $this->date ??= null !== $this->configured && '' !== trim($this->configured)
            ? self::parse($this->configured)
            : new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
    }

    /**
     * Instant relatif à la date de référence, dans le fuseau donné, rendu en UTC.
     * `$modifier` suit la syntaxe de `DateTimeImmutable::modify()` : `+2 days 09:30`, `-1 week`….
     */
    public function at(string $modifier, string $timezone = 'UTC'): \DateTimeImmutable
    {
        $local = new \DateTimeImmutable($this->get()->format('Y-m-d').' 00:00:00', new \DateTimeZone($timezone));

        return $local->modify($modifier)->setTimezone(new \DateTimeZone('UTC'));
    }

    private static function parse(string $date): \DateTimeImmutable
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($date), new \DateTimeZone('UTC'));
        if (false === $parsed || $parsed->format('Y-m-d') !== trim($date)) {
            throw new \InvalidArgumentException(\sprintf('Date de référence invalide : « %s » (attendu : AAAA-MM-JJ).', $date));
        }

        return $parsed;
    }
}

<?php

declare(strict_types=1);

namespace App\Account\Instance;

use App\Entity\InstanceSettings;
use App\Security\Http\ApiProblemException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Réglages de l'instance (INST-02) : une ligne unique, créée à la première écriture. Tant qu'elle
 * n'existe pas, les valeurs par défaut viennent de la configuration (`APP_INSTANCE_NAME`, première
 * langue de `app.locales`) : une lecture n'écrit jamais.
 *
 * La ligne sert aussi de **verrou global** pour les invariants d'instance (« au moins un
 * super-administrateur actif », SEC-14) : voir `synchronized()`.
 */
final readonly class InstanceSettingsStore
{
    /**
     * @param non-empty-list<string> $locales
     */
    public function __construct(
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        #[Autowire(env: 'APP_INSTANCE_NAME')]
        private string $defaultName,
        #[Autowire(param: 'app.locales')]
        private array $locales,
    ) {
    }

    /**
     * Réglages courants (objet non persisté si la ligne n'existe pas encore).
     */
    public function current(): InstanceSettings
    {
        return $this->em->find(InstanceSettings::class, InstanceSettings::SINGLETON_ID) ?? $this->defaults();
    }

    /**
     * @return non-empty-list<string>
     */
    public function locales(): array
    {
        return $this->locales;
    }

    public function normalizeLocale(?string $locale): string
    {
        return null !== $locale && \in_array($locale, $this->locales, true) ? $locale : $this->current()->getDefaultLocale();
    }

    /**
     * Exécute `$work` dans une transaction, la ligne des réglages étant verrouillée en écriture :
     * deux appels concurrents s'exécutent l'un après l'autre. `$work` reçoit les réglages. `$work`
     * lève ses refus métier (`ApiProblemException`) **avant** de modifier quoi que ce soit.
     *
     * @template T
     *
     * @param callable(InstanceSettings): T $work
     *
     * @return T
     */
    public function synchronized(callable $work): mixed
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $now = $this->clock->now()->format('Y-m-d H:i:s');
            $connection->executeStatement(
                'INSERT INTO instance_settings (id, name, default_locale, updated_at, legal_notice, privacy_policy, registration_open, service_worker_enabled, version)
                 VALUES (:id, :name, :locale, :now, \'\', \'\', true, true, 1) ON CONFLICT (id) DO NOTHING',
                ['id' => InstanceSettings::SINGLETON_ID, 'name' => mb_substr($this->defaultName, 0, 120), 'locale' => $this->locales[0], 'now' => $now],
            );

            $settings = $this->em->find(InstanceSettings::class, InstanceSettings::SINGLETON_ID, LockMode::PESSIMISTIC_WRITE);
            \assert($settings instanceof InstanceSettings);
            $this->em->refresh($settings);

            $result = $work($settings);
            $this->em->flush();
            $connection->commit();

            return $result;
        } catch (ApiProblemException $refusal) {
            // Refus métier (409…) : levé avant toute modification, l'unité de travail reste saine.
            $connection->rollBack();

            throw $refusal;
        } catch (\Throwable $error) {
            $this->em->close();
            $connection->rollBack();

            throw $error;
        }
    }

    private function defaults(): InstanceSettings
    {
        return new InstanceSettings(mb_substr($this->defaultName, 0, 120), $this->locales[0], $this->clock->now());
    }
}

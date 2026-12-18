<?php

declare(strict_types=1);

namespace App\Security\Demo;

use App\DataFixtures\ReferenceDate;
use App\Domain\File\FileStorage;
use Doctrine\Bundle\FixturesBundle\Loader\SymfonyFixturesLoader;
use Doctrine\Common\DataFixtures\Executor\ORMExecutor;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Remise à zéro de l'instance de démonstration (DEMO-02, SEC-19) : base vidée (sessions, liens,
 * journal et file d'attente compris), données d'exemple rechargées à la date du jour, fichiers
 * envoyés effacés, limites de débit oubliées.
 *
 * **Vue des visiteurs.** Tout se passe dans une seule transaction : `TRUNCATE` prend un verrou
 * exclusif, donc une requête arrivée pendant le rechargement (une à deux secondes) attend, puis lit
 * les nouvelles données. Personne ne voit de base vide ou à moitié chargée, et un échec laisse
 * l'état précédent intact. Les fichiers ne sont effacés qu'après la validation.
 *
 * **Garde-fous.** Refus hors du mode démonstration ; refus aussi si la base contient des comptes
 * mais aucun compte de démonstration : `APP_DEMO=1` posé par erreur sur l'instance d'une
 * association n'efface rien.
 */
final readonly class DemoReset
{
    /** Table conservée : l'historique des migrations décrit le schéma, pas les données. */
    private const string MIGRATIONS_TABLE = 'doctrine_migration_versions';
    private const int ATTEMPTS = 5;

    public function __construct(
        private DemoMode $demo,
        private EntityManagerInterface $em,
        #[Autowire(service: 'doctrine.fixtures.loader')]
        private SymfonyFixturesLoader $fixtures,
        private ReferenceDate $referenceDate,
        private FileStorage $storage,
        private ClockInterface $clock,
        #[Autowire(service: 'cache.app')]
        private CacheItemPoolInterface $cache,
        #[Autowire(service: 'cache.rate_limiter')]
        private CacheItemPoolInterface $rateLimits,
    ) {
    }

    /**
     * Vrai si aucun compte n'existe : premier démarrage de l'instance.
     *
     * @throws DemoResetRefused
     */
    public function isEmpty(): bool
    {
        $this->ensureEnabled();

        return 0 === $this->count('SELECT COUNT(*) FROM app_user');
    }

    /**
     * @param string|null $referenceDate date de référence (AAAA-MM-JJ) ; par défaut, aujourd'hui (UTC)
     *
     * @return int nombre de fichiers envoyés effacés
     *
     * @throws DemoResetRefused
     */
    public function reset(?string $referenceDate = null): int
    {
        $this->ensureEnabled();
        // Toujours fixée ici : le processus de fond garde ses services d'une exécution à l'autre.
        $this->referenceDate->set($referenceDate ?? $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d'));

        $connection = $this->em->getConnection();
        $this->em->clear();
        $this->beginEmpty($connection);
        try {
            // Relevé une fois les verrous pris : un envoi en cours est soit terminé (son fichier est
            // dans la liste), soit bloqué, et échouera sans écrire faute de lieu ou d'évènement.
            $previous = $this->storedNames();
            new ORMExecutor($this->em)->execute(array_values($this->fixtures->getFixtures()), true);
            $connection->commit();
        } catch (\Throwable $error) {
            $connection->rollBack();
            throw $error;
        }
        $this->em->clear();

        $deleted = $this->deleteFiles($previous);
        $this->rateLimits->clear();
        $this->cache->clear();

        return $deleted;
    }

    /**
     * Ouvre la transaction et vide toutes les tables. Une requête en cours peut provoquer un
     * interblocage, que PostgreSQL résout en annulant l'une des deux : on recommence.
     */
    private function beginEmpty(Connection $connection): void
    {
        for ($attempt = 1;; ++$attempt) {
            $connection->beginTransaction();
            try {
                $this->ensureDemonstrationDatabase();
                $tables = $connection->fetchFirstColumn(
                    "SELECT quote_ident(table_name) FROM information_schema.tables
                     WHERE table_schema = current_schema() AND table_type = 'BASE TABLE' AND table_name <> :migrations ORDER BY table_name",
                    ['migrations' => self::MIGRATIONS_TABLE],
                );
                $connection->executeStatement('TRUNCATE '.implode(', ', array_filter($tables, is_string(...))).' RESTART IDENTITY CASCADE');

                return;
            } catch (DeadlockException $deadlock) {
                $connection->rollBack();
                if ($attempt >= self::ATTEMPTS) {
                    throw $deadlock;
                }
                usleep(200_000 * $attempt);
            } catch (\Throwable $error) {
                $connection->rollBack();
                throw $error;
            }
        }
    }

    private function ensureEnabled(): void
    {
        if (!$this->demo->isEnabled()) {
            throw new DemoResetRefused('Le mode démonstration n\'est pas actif (APP_DEMO) : rien n\'a été effacé.');
        }
    }

    private function ensureDemonstrationDatabase(): void
    {
        if (!$this->isEmpty() && 0 === $this->count('SELECT COUNT(*) FROM app_user WHERE demo')) {
            throw new DemoResetRefused('Cette base contient des comptes, mais aucun compte de démonstration : ce n\'est pas celle d\'une démonstration. Rien n\'a été effacé ; vérifiez APP_DEMO et DATABASE_URL.');
        }
    }

    /**
     * @param list<string> $names
     */
    private function deleteFiles(array $names): int
    {
        $kept = $this->em->getConnection()->fetchFirstColumn('SELECT storage_name FROM stored_file');
        $obsolete = array_diff($names, array_filter($kept, is_string(...)));
        foreach ($obsolete as $name) {
            $this->storage->delete($name);
        }

        return \count($obsolete);
    }

    /**
     * Noms de tous les fichiers du stockage, y compris ceux dont la ligne a disparu.
     *
     * @return list<string>
     */
    private function storedNames(): array
    {
        // Même dossier que le service de fichiers, qui ne l'expose pas : <dossier>/<2 car.>/<nom>.
        $directory = \dirname($this->storage->path(str_repeat('0', 40)), 2);
        $names = array_map(basename(...), glob($directory.'/[0-9a-f][0-9a-f]/*') ?: []);

        return array_values(array_filter($names, static fn (string $name): bool => 1 === preg_match('/^[a-f0-9]{40}$/', $name)));
    }

    private function count(string $sql): int
    {
        $value = $this->em->getConnection()->fetchOne($sql);

        return is_numeric($value) ? (int) $value : 0;
    }
}

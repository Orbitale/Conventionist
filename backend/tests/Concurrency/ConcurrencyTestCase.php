<?php

declare(strict_types=1);

namespace App\Tests\Concurrency;

use App\Tests\Security\Tooling\Services;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\Process;

/**
 * Socle des tests de concurrence (ARCHITECTURE §5.1) : de **vrais processus parallèles**, hors
 * transaction de test, sur la base dédiée (`make test-concurrency`).
 *
 *     #[Group('concurrency')]
 *     #[Group('gauge')]                       // sous-groupe : make test-concurrency GROUP=gauge
 *     final class GaugeTest extends ConcurrencyTestCase
 *     {
 *         public function testLastSeat(): void
 *         {
 *             $sessionId = …;                 // données créées et validées (commit) par le test
 *             $results = $this->race([
 *                 [RegisterTask::class, ['session' => $sessionId, 'user' => $a]],
 *                 [RegisterTask::class, ['session' => $sessionId, 'user' => $b]],
 *             ]);
 *             self::assertCount(1, self::succeeded($results));
 *         }
 *     }
 *
 * Chaque tâche (`ConcurrentTask`) tourne dans son processus PHP avec son noyau et sa connexion ;
 * toutes attendent une barrière commune et partent au même instant. La base est vidée avant
 * chaque test : rien n'est annulé automatiquement, les données sont réellement validées.
 */
abstract class ConcurrencyTestCase extends KernelTestCase
{
    private const int BARRIER_KEY = 778_001;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->truncateAll();
    }

    protected function em(): EntityManagerInterface
    {
        return Services::get(static::getContainer(), EntityManagerInterface::class);
    }

    protected function connection(): Connection
    {
        return $this->em()->getConnection();
    }

    /**
     * Lance les tâches en parallèle et rend leurs résultats, dans l'ordre des tâches.
     *
     * @param list<array{class-string<ConcurrentTask>, array<string, scalar|null>}> $tasks
     *
     * @return list<array<string, scalar|null>>
     */
    protected function race(array $tasks, float $timeout = 60.0): array
    {
        $connection = $this->connection();
        $connection->executeQuery('SELECT pg_advisory_lock(:key)', ['key' => self::BARRIER_KEY]);

        $env = ['APP_ENV' => 'test', 'APP_DEBUG' => '0'];
        $processes = [];
        try {
            foreach ($tasks as [$class, $arguments]) {
                $process = new Process([\PHP_BINARY, '-d', 'xdebug.mode=off', __DIR__.'/worker.php', $class, json_encode($arguments, \JSON_THROW_ON_ERROR), (string) self::BARRIER_KEY], \dirname(__DIR__, 2), $env, null, $timeout);
                $process->start();
                $processes[] = $process;
            }

            // Tous prêts (noyau démarré, connexion ouverte) avant de lever la barrière.
            $deadline = microtime(true) + $timeout;
            foreach ($processes as $process) {
                while (!str_contains($process->getOutput(), "READY\n")) {
                    if (!$process->isRunning() || microtime(true) > $deadline) {
                        self::fail('Un processus de concurrence n\'a pas démarré : '.$process->getOutput().$process->getErrorOutput());
                    }
                    usleep(10_000);
                }
            }
            // … et réellement bloqués sur la barrière.
            $waiting = 0;
            while ($waiting < \count($processes) && microtime(true) < $deadline) {
                $waiting = $this->scalar("SELECT COUNT(*) FROM pg_locks WHERE locktype = 'advisory' AND objid = :key AND NOT granted", ['key' => self::BARRIER_KEY]);
                usleep(10_000);
            }
        } finally {
            $connection->executeQuery('SELECT pg_advisory_unlock(:key)', ['key' => self::BARRIER_KEY]);
        }

        $results = [];
        foreach ($processes as $index => $process) {
            $process->wait();
            $lines = array_values(array_filter(explode("\n", trim($process->getOutput()))));
            $last = json_decode((string) end($lines), true);
            if (!\is_array($last) || !\is_array($last['result'] ?? null)) {
                self::fail(\sprintf('Tâche %d (%s) en erreur : %s %s', $index, $tasks[$index][0], $process->getOutput(), $process->getErrorOutput()));
            }
            /** @var array<string, scalar|null> $result */
            $result = $last['result'];
            $results[] = $result;
        }
        $this->em()->clear();

        return $results;
    }

    /**
     * @param list<array<string, scalar|null>> $results
     *
     * @return list<array<string, scalar|null>> résultats des tâches qui n'ont pas été refusées
     */
    protected static function succeeded(array $results): array
    {
        return array_values(array_filter($results, static fn (array $r): bool => !isset($r['refused'])));
    }

    /**
     * @param list<array<string, scalar|null>> $results
     *
     * @return list<string> codes de refus, triés
     */
    protected static function refusals(array $results): array
    {
        $codes = array_map(static fn (array $r): string => (string) $r['refused'], array_filter($results, static fn (array $r): bool => isset($r['refused'])));
        sort($codes);

        return $codes;
    }

    /**
     * Première colonne de la première ligne, en entier (comptages).
     *
     * @param array<string, mixed> $params
     */
    protected function scalar(string $sql, array $params = []): int
    {
        $value = $this->connection()->fetchOne($sql, $params);

        return is_numeric($value) ? (int) $value : throw new \LogicException('Valeur non numérique : '.$sql);
    }

    private function truncateAll(): void
    {
        $connection = $this->connection();
        /** @var list<string> $tables */
        $tables = $connection->fetchFirstColumn("SELECT quote_ident(table_name) FROM information_schema.tables WHERE table_schema = current_schema() AND table_type = 'BASE TABLE'");
        if ([] !== $tables) {
            $connection->executeStatement('TRUNCATE '.implode(', ', $tables).' RESTART IDENTITY CASCADE');
        }
    }
}

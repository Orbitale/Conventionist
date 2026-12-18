<?php

declare(strict_types=1);

/*
 * Processus de travail des tests de concurrence. Lancé par ConcurrencyTestCase::race() :
 *
 *     php tests/Concurrency/worker.php <classe de tâche> <arguments JSON> <clé de barrière>
 *
 * Il démarre le noyau, annonce « READY », attend que le test lève la barrière (verrou consultatif
 * PostgreSQL tenu par le test), exécute la tâche et écrit son résultat en JSON sur la dernière ligne.
 */

use App\Kernel;
use App\Security\Http\ApiProblemException;
use App\Tests\Concurrency\ConcurrentTask;
use App\Tests\Security\Tooling\Services;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Container\ContainerInterface;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 2).'/vendor/autoload.php';

/** @var list<string> $arguments */
$arguments = $_SERVER['argv'] ?? [];
[, $taskClass, $json, $barrier] = $arguments + [null, '', '{}', '0'];

new Dotenv()->bootEnv(dirname(__DIR__, 2).'/.env');
$kernel = new Kernel('test', false);
$kernel->boot();
$container = Services::get($kernel->getContainer(), ContainerInterface::class, 'test.service_container');

try {
    $task = new $taskClass();
    if (!$task instanceof ConcurrentTask) {
        throw new LogicException($taskClass.' n\'est pas une ConcurrentTask.');
    }
    /** @var array<string, scalar|null> $arguments */
    $arguments = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);

    $connection = Services::get($container, EntityManagerInterface::class)->getConnection();
    $connection->executeQuery('SELECT 1');
    fwrite(\STDOUT, "READY\n");
    fflush(\STDOUT);
    // Barrière : bloque tant que le test tient le verrou exclusif, puis tous partent ensemble.
    $connection->executeQuery('SELECT pg_advisory_lock_shared(:key)', ['key' => (int) $barrier]);
    $connection->executeQuery('SELECT pg_advisory_unlock_shared(:key)', ['key' => (int) $barrier]);

    try {
        $result = $task->run($container, $arguments);
    } catch (ApiProblemException $refusal) {
        $result = ['refused' => $refusal->problemCode];
    }
    fwrite(\STDOUT, json_encode(['result' => $result], \JSON_THROW_ON_ERROR)."\n");
    exit(0);
} catch (Throwable $error) {
    fwrite(\STDOUT, json_encode(['error' => $error::class.': '.$error->getMessage()])."\n");
    exit(1);
}

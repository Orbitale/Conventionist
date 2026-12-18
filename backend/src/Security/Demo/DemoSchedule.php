<?php

declare(strict_types=1);

namespace App\Security\Demo;

use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Réinitialisation quotidienne de la démonstration (DEMO-02), par le service `worker` de production
 * (`messenger:consume --all`) : seul mécanisme de planification, aucun cron à installer. Hors du
 * mode démonstration, le calendrier est vide.
 */
#[AsSchedule('demo')]
final readonly class DemoSchedule implements ScheduleProviderInterface
{
    /** Première échéance ; les suivantes tombent toutes les 24 h, donc toujours à 4 h UTC. */
    private const string FIRST_RESET = '2026-01-01T04:00:00+00:00';

    public function __construct(
        private DemoMode $demo,
        #[Autowire(service: 'cache.scheduler')]
        private CacheInterface $state,
    ) {
    }

    public function getSchedule(): Schedule
    {
        // État conservé : le processus de fond redémarre chaque heure, une échéance tombée pendant ce
        // temps est rattrapée (une fois) au démarrage suivant.
        $schedule = new Schedule()->stateful($this->state)->processOnlyLastMissedRun(true);
        if ($this->demo->isEnabled()) {
            $schedule->add(RecurringMessage::every('24 hours', new RunCommandMessage('app:demo:reset --no-interaction'), new \DateTimeImmutable(self::FIRST_RESET)));
        }

        return $schedule;
    }

    /**
     * Instant de la prochaine réinitialisation, strictement après `$now`.
     */
    public static function nextReset(\DateTimeImmutable $now): \DateTimeImmutable
    {
        $first = new \DateTimeImmutable(self::FIRST_RESET);
        $days = intdiv(max(0, $now->getTimestamp() - $first->getTimestamp()), 86400) + 1;

        return $first->modify(\sprintf('+%d days', $days));
    }
}

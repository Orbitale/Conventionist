<?php

declare(strict_types=1);

namespace App\Domain\Event\Maintenance;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:event:maintenance', description: 'Annonce (30 jours avant) puis effectue l\'anonymisation des évènements terminés depuis 24 mois.')]
final readonly class EventMaintenanceCommand
{
    public function __construct(private EventMaintenance $maintenance)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        foreach (($this->maintenance)() as $what => $count) {
            $io->writeln(\sprintf('%s : %d', $what, $count));
        }

        return Command::SUCCESS;
    }
}

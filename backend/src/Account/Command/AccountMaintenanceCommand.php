<?php

declare(strict_types=1);

namespace App\Account\Command;

use App\Account\Maintenance\AccountMaintenance;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:account:maintenance', description: 'Supprime les comptes non vérifiés (7 jours) et purge journal d\'audit (12 mois), jetons, sessions et invitations échus.')]
final readonly class AccountMaintenanceCommand
{
    public function __construct(private AccountMaintenance $maintenance)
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

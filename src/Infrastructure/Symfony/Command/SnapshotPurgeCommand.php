<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\Command;

use Nowo\DnsKitBundle\Application\DnsSnapshotMaintenance;
use Nowo\TransactionContract\ConcurrencyConflict;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `nowo:dns-kit:snapshot:purge`: deletes the zone tombstones older than `snapshot.tombstone_days` with their records
 * (Q-DNS-10), in chunks of 500 rows. Schedule it daily.
 */
#[AsCommand(name: 'nowo:dns-kit:snapshot:purge', description: 'Delete expired DNS zone tombstones')]
final class SnapshotPurgeCommand extends Command
{
    /**
     * Builds the command.
     */
    public function __construct(private readonly DnsSnapshotMaintenance $maintenance)
    {
        parent::__construct();
    }

    /**
     * {@inheritDoc}
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = CommandSupport::style($input, $output);

        try {
            $deleted = $this->maintenance->purgeTombstones();
        } catch (ConcurrencyConflict $e) {
            return CommandSupport::fail($io, $e);
        }
        $io->success($deleted . ' snapshot row(s) of expired tombstones deleted.');

        return Command::SUCCESS;
    }
}

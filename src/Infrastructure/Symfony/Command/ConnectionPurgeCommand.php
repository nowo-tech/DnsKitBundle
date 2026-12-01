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
 * `nowo:dns-kit:connection:purge`: finishes the connection removals that were interrupted (contract section 10): every
 * connection left in `removing` loses its snapshot in chunks, then its row. Safe to run at any time.
 */
#[AsCommand(name: 'nowo:dns-kit:connection:purge', description: 'Finish interrupted DNS connection removals')]
final class ConnectionPurgeCommand extends Command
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
            $count = $this->maintenance->purgeRemovingConnections();
        } catch (ConcurrencyConflict $e) {
            return CommandSupport::fail($io, $e);
        }
        $io->success($count . ' removed connection(s) purged.');

        return Command::SUCCESS;
    }
}

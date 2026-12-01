<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\Command;

use Nowo\DnsKitBundle\Application\DnsSnapshotRefresher;
use Nowo\DnsKitBundle\Domain\Dto\RefreshReport;
use Nowo\DnsKitBundle\Domain\Enum\RefreshOutcome;
use Nowo\DnsKitBundle\Domain\Enum\RefreshReason;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\TransactionContract\ConcurrencyConflict;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function array_map;
use function count;

/**
 * `nowo:dns-kit:refresh [<connection id>] [--tenant=] [--all] [--requested]`: runs snapshot refreshes now (contract
 * section 9): one connection of the tenant, every connection of the tenant, or every active connection of every
 * tenant (`--all`, the scheduled run; `--requested` only those with a pending request, the run that replaces
 * Messenger when it is not installed). A system context: each tenant's gate applies, the person check does not.
 * Exit 1 when a run failed.
 */
#[AsCommand(name: 'nowo:dns-kit:refresh', description: 'Refresh the DNS snapshot from the provider')]
final class RefreshCommand extends Command
{
    /**
     * Builds the command.
     */
    public function __construct(private readonly DnsSnapshotRefresher $refresher, private readonly CommandSupport $support)
    {
        parent::__construct();
    }

    /**
     * {@inheritDoc}
     */
    protected function configure(): void
    {
        $this->addArgument('id', InputArgument::OPTIONAL, 'Connection id (default: every connection of the tenant)')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Every active connection of every tenant (the scheduled run)')
            ->addOption('requested', null, InputOption::VALUE_NONE, 'With --all: only connections with a pending refresh request');
        CommandSupport::contextOptions($this);
    }

    /**
     * {@inheritDoc}
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = CommandSupport::style($input, $output);

        try {
            if ($input->getOption('all') === true) {
                $reports = $this->refresher->refreshAll($input->getOption('requested') === true);
            } else {
                $context = $this->support->context($input);
                $id      = CommandSupport::argument($input, 'id');
                $reports = $id === '' ? $this->refresher->refreshTenant($context) : [$this->refresher->refreshNow($context, new ConnectionId($id), RefreshReason::Manual)];
            }
        } catch (DnsKitException|ConcurrencyConflict $e) {
            return CommandSupport::fail($io, $e);
        }
        $failed = 0;
        $io->table(['Connection', 'Outcome', 'Code', 'Zones', 'Records', 'Added', 'Changed', 'Removed', 'ms'], array_map(static function (RefreshReport $r) use (&$failed): array {
            $failed += $r->outcome === RefreshOutcome::Failed ? 1 : 0;

            return [$r->connection->value, $r->outcome->value . ($r->skipReason !== null ? ' (' . $r->skipReason . ')' : ''), $r->errorCode ?? '', $r->zoneCount, $r->recordCount, $r->added, $r->changed, $r->removed, $r->durationMs];
        }, $reports));
        if ($failed > 0) {
            $io->error($failed . ' of ' . count($reports) . ' refresh run(s) failed; the snapshot keeps the last good data.');

            return Command::FAILURE;
        }
        $io->success(count($reports) . ' connection(s) handled.');

        return Command::SUCCESS;
    }
}

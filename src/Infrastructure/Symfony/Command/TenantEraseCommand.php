<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\Command;

use Nowo\DnsKitBundle\Application\DnsSnapshotMaintenance;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\TransactionContract\ConcurrencyConflict;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `nowo:dns-kit:tenant:erase <tenant> --force`: deletes everything the kit holds for a tenant (connections with their
 * sealed tokens, snapshot, refresh states, write log) in chunks of 500 rows, for account deletion (Q-DNS-10). Nothing
 * is called at the provider: the zones stay in the tenant's provider account. Without `--force` it only says what it
 * would do.
 */
#[AsCommand(name: 'nowo:dns-kit:tenant:erase', description: 'Delete all DNS kit data of a tenant')]
final class TenantEraseCommand extends Command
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
    protected function configure(): void
    {
        $this->addArgument('tenant', InputArgument::REQUIRED, 'Tenant id')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Really delete');
    }

    /**
     * {@inheritDoc}
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = CommandSupport::style($input, $output);

        try {
            $tenant = new TenantRef(CommandSupport::argument($input, 'tenant'));
            if ($input->getOption('force') !== true) {
                throw new DnsValidationException('force_required');
            }
            $deleted = $this->maintenance->eraseTenant($tenant);
        } catch (DnsKitException|ConcurrencyConflict $e) {
            return CommandSupport::fail($io, $e);
        }
        $io->success($deleted . ' row(s) of tenant ' . $tenant->value . ' deleted.');

        return Command::SUCCESS;
    }
}

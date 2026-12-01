<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\Command;

use Nowo\DnsKitBundle\Application\DnsConnectionServiceInterface;
use Nowo\DnsKitBundle\Application\DnsSnapshotMaintenance;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\TransactionContract\ConcurrencyConflict;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function is_string;
use function preg_match;

/**
 * `nowo:dns-kit:connection:remove <id> --expected-version=N`: removes a connection and its sealed token (the version
 * printed by `connection:list`, so a concurrent change is not removed blindly); with the snapshot on, its snapshot is
 * purged right after.
 */
#[AsCommand(name: 'nowo:dns-kit:connection:remove', description: 'Remove a DNS provider connection')]
final class ConnectionRemoveCommand extends Command
{
    /**
     * Builds the command.
     */
    public function __construct(private readonly DnsConnectionServiceInterface $connections, private readonly CommandSupport $support, private readonly ?DnsSnapshotMaintenance $maintenance = null)
    {
        parent::__construct();
    }

    /**
     * {@inheritDoc}
     */
    protected function configure(): void
    {
        $this->addArgument('id', InputArgument::REQUIRED, 'Connection id')
            ->addOption('expected-version', null, InputOption::VALUE_REQUIRED, 'The version shown by connection:list');
        CommandSupport::contextOptions($this);
    }

    /**
     * {@inheritDoc}
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = CommandSupport::style($input, $output);

        try {
            $version = $input->getOption('expected-version');
            if (!is_string($version) || preg_match('/\A[1-9][0-9]{0,8}\z/D', $version) !== 1) {
                throw new DnsValidationException('version_required');
            }
            $id      = new ConnectionId(CommandSupport::argument($input, 'id'));
            $context = $this->support->context($input);
            // @igor-ignore - a service call that writes to the database, not a change of the injected service.
            $this->connections->remove($context, $id, (int) $version);
            // With the snapshot on, the console purges at once (no web request to protect); a conflict leaves it to
            // connection:purge.
            $this->maintenance?->purgeConnection($context->tenant, $id);
        } catch (DnsKitException|ConcurrencyConflict $e) {
            return CommandSupport::fail($io, $e);
        }
        $io->success('Connection ' . $id->value . ' removed.');

        return Command::SUCCESS;
    }
}

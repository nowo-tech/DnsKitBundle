<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\Command;

use Nowo\DnsKitBundle\Application\DnsConnectionServiceInterface;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\TransactionContract\ConcurrencyConflict;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `nowo:dns-kit:connection:check <id>`: checks a stored connection's token again and prints its status and scopes.
 */
#[AsCommand(name: 'nowo:dns-kit:connection:check', description: 'Check a stored DNS connection token again')]
final class ConnectionCheckCommand extends Command
{
    /**
     * Builds the command.
     */
    public function __construct(private readonly DnsConnectionServiceInterface $connections, private readonly CommandSupport $support)
    {
        parent::__construct();
    }

    /**
     * {@inheritDoc}
     */
    protected function configure(): void
    {
        $this->addArgument('id', InputArgument::REQUIRED, 'Connection id');
        CommandSupport::contextOptions($this);
    }

    /**
     * {@inheritDoc}
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = CommandSupport::style($input, $output);

        try {
            $view = $this->connections->recheck($this->support->context($input), new ConnectionId(CommandSupport::argument($input, 'id')));
        } catch (DnsKitException|ConcurrencyConflict $e) {
            return CommandSupport::fail($io, $e);
        }
        $rows = [];
        foreach ($view->scopes as $scope => $state) {
            $rows[] = [$scope, $state->value];
        }
        $io->definitionList(['status' => $view->status->value], ['token' => $view->tokenStatus->value . ' (****' . $view->tokenLast4 . ')']);
        $io->table(['scope', 'state'], $rows);

        return Command::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\Command;

use Nowo\DnsKitBundle\Application\DnsConnectionServiceInterface;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `nowo:dns-kit:connection:list`: the tenant's connections (id, label, provider, last four characters, statuses,
 * version). Never a token.
 */
#[AsCommand(name: 'nowo:dns-kit:connection:list', description: 'List the DNS provider connections of a tenant')]
final class ConnectionListCommand extends Command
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
        CommandSupport::contextOptions($this);
    }

    /**
     * {@inheritDoc}
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = CommandSupport::style($input, $output);

        try {
            $views = $this->connections->list($this->support->context($input));
        } catch (DnsKitException $e) {
            return CommandSupport::fail($io, $e);
        }
        $rows = [];
        foreach ($views as $view) {
            $rows[] = [$view->id->value, $view->label, $view->provider->value, '****' . $view->tokenLast4, $view->tokenStatus->value, $view->status->value, (string) $view->version];
        }
        $io->table(['id', 'label', 'provider', 'token', 'token status', 'status', 'version'], $rows);

        return Command::SUCCESS;
    }
}

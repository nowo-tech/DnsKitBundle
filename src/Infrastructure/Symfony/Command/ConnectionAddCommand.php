<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\Command;

use Nowo\DnsKitBundle\Application\DnsConnectionServiceInterface;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Value\ConnectionLabel;
use Nowo\DnsKitBundle\Domain\Value\ProviderKey;
use Nowo\TransactionContract\ConcurrencyConflict;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function is_string;

/**
 * `nowo:dns-kit:connection:add <label>`: checks a token (hidden prompt, or the first line of STDIN) and stores it
 * sealed for the tenant. Prints the connection id and the token's last four characters.
 */
#[AsCommand(name: 'nowo:dns-kit:connection:add', description: 'Add a DNS provider connection (token from a hidden prompt or STDIN)')]
final class ConnectionAddCommand extends Command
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
        $this->addArgument('label', InputArgument::REQUIRED, 'Connection label (unique per tenant)')
            ->addOption('provider', null, InputOption::VALUE_REQUIRED, 'Provider key (default: cloudflare)');
        CommandSupport::contextOptions($this);
    }

    /**
     * {@inheritDoc}
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = CommandSupport::style($input, $output);

        try {
            $context  = $this->support->context($input);
            $label    = new ConnectionLabel(CommandSupport::argument($input, 'label'));
            $provider = $input->getOption('provider');
            // @igor-ignore - a service call that writes to the database, not a change of the injected service.
            $view = $this->connections->add($context, $label, CommandSupport::readToken($input, $output), is_string($provider) && $provider !== '' ? new ProviderKey($provider) : null);
        } catch (DnsKitException|ConcurrencyConflict $e) {
            return CommandSupport::fail($io, $e);
        }
        $io->success('Connection ' . $view->id->value . ' added (token ****' . $view->tokenLast4 . ', version ' . $view->version . ').');

        return Command::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\Command;

use Nowo\DnsKitBundle\Application\DnsZoneServiceInterface;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function implode;
use function is_string;

/**
 * `nowo:dns-kit:zones:list <connection>`: one page of the connection's zones, live from the provider.
 */
#[AsCommand(name: 'nowo:dns-kit:zones:list', description: 'List the zones of a DNS connection (live)')]
final class ZonesListCommand extends Command
{
    /**
     * Builds the command.
     */
    public function __construct(private readonly DnsZoneServiceInterface $zones, private readonly CommandSupport $support)
    {
        parent::__construct();
    }

    /**
     * {@inheritDoc}
     */
    protected function configure(): void
    {
        $this->addArgument('connection', InputArgument::REQUIRED, 'Connection id')
            ->addOption('cursor', null, InputOption::VALUE_REQUIRED, 'Cursor of the page (printed after the previous one)');
        CommandSupport::contextOptions($this);
    }

    /**
     * {@inheritDoc}
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = CommandSupport::style($input, $output);

        try {
            $cursor = $input->getOption('cursor');
            $page   = $this->zones->listLive($this->support->context($input), new ConnectionId(CommandSupport::argument($input, 'connection')), is_string($cursor) ? $cursor : null);
        } catch (DnsKitException $e) {
            return CommandSupport::fail($io, $e);
        }
        $rows = [];
        foreach ($page->items as $zone) {
            $rows[] = [$zone->id->value, $zone->name->unicode(), $zone->status->value, implode(' ', $zone->nameServers)];
        }
        $io->table(['id', 'name', 'status', 'name servers'], $rows);
        if ($page->nextCursor !== null) {
            $io->writeln('Next page: --cursor=' . $page->nextCursor);
        }

        return Command::SUCCESS;
    }
}

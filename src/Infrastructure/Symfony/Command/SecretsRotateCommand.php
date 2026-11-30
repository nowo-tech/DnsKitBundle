<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\Command;

use Nowo\DnsKitBundle\Application\SecretRotation;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function array_keys;
use function array_map;
use function is_string;
use function max;
use function min;

/**
 * `nowo:dns-kit:secrets:rotate`: re-seals the tokens sealed under an older key with the current one (every tenant).
 * Exit 1 when some tokens could not be re-sealed (invalid, key missing, or changed meanwhile: run it again).
 */
#[AsCommand(name: 'nowo:dns-kit:secrets:rotate', description: 'Re-seal DNS provider tokens with the current key')]
final class SecretsRotateCommand extends Command
{
    /**
     * Builds the command.
     */
    public function __construct(private readonly SecretRotation $rotation)
    {
        parent::__construct();
    }

    /**
     * {@inheritDoc}
     */
    protected function configure(): void
    {
        $this->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Connections per page (1-500)', '100');
    }

    /**
     * {@inheritDoc}
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = CommandSupport::style($input, $output);
        $batch  = $input->getOption('batch');
        $counts = $this->rotation->rotate(max(1, min(500, is_string($batch) ? (int) $batch : 100)));
        $io->definitionList(...array_map(static fn (string $k, int $v): array => [$k => (string) $v], array_keys($counts), $counts));
        if ($counts['skipped'] + $counts['invalid'] + $counts['unavailable'] > 0) {
            $io->warning('Some tokens were not re-sealed; see the counts above.');

            return Command::FAILURE;
        }
        $io->success('Every token is sealed with the current key.');

        return Command::SUCCESS;
    }
}

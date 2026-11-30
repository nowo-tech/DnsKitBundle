<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\Command;

use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use Nowo\DnsKitBundle\Domain\Port\DnsTenantResolverInterface;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\DnsApiToken;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\TransactionContract\ConcurrencyConflict;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;

use function fgets;
use function is_resource;
use function is_string;
use function rtrim;

use const STDIN;

/**
 * Shared console plumbing: the `--tenant` / `--actor` options and the system context they build (the console is an
 * operator tool: the tenant gate applies, the person check does not), the token read from a hidden prompt or the
 * first line of STDIN (never an argument: process lists and shell history would show it), and failures printed as
 * code + static message, never a trace.
 *
 * @internal
 */
final readonly class CommandSupport
{
    /**
     * Wires the tenant resolver (the default `--tenant`).
     */
    public function __construct(private DnsTenantResolverInterface $tenants)
    {
    }

    /**
     * Adds `--tenant` and `--actor`.
     */
    public static function contextOptions(Command $command): void
    {
        $command
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'Tenant id (default: the tenant resolver\'s current tenant)')
            ->addOption('actor', null, InputOption::VALUE_REQUIRED, 'Actor id recorded in events and audit');
    }

    /**
     * The system context of the options.
     *
     * @throws DnsValidationException `tenant_required` without a tenant
     */
    public function context(InputInterface $input): DnsCommandContext
    {
        $tenant = $input->getOption('tenant');
        $actor  = $input->getOption('actor');
        $ref    = is_string($tenant) && $tenant !== '' ? new TenantRef($tenant) : $this->tenants->current();

        return DnsCommandContext::system($ref ?? throw new DnsValidationException('tenant_required'), is_string($actor) && $actor !== '' ? new ActorRef($actor) : null);
    }

    /**
     * The token: a hidden prompt when interactive, else the first line of the input stream.
     *
     * @throws DnsValidationException `token_invalid` when nothing was given
     */
    public static function readToken(InputInterface $input, OutputInterface $output): DnsApiToken
    {
        if ($input->isInteractive()) {
            $answer = (new QuestionHelper())->ask($input, $output, (new Question('API token (input hidden): '))->setHidden(true)->setHiddenFallback(false));

            return new DnsApiToken(is_string($answer) ? $answer : '');
        }
        $stream = $input instanceof StreamableInputInterface ? $input->getStream() : null;
        $line   = fgets(is_resource($stream) ? $stream : STDIN);

        return new DnsApiToken(is_string($line) ? rtrim($line, "\r\n") : '');
    }

    /**
     * A string argument ('' when missing).
     */
    public static function argument(InputInterface $input, string $name): string
    {
        $value = $input->getArgument($name);

        return is_string($value) ? $value : '';
    }

    /**
     * The error-output style.
     */
    public static function style(InputInterface $input, OutputInterface $output): SymfonyStyle
    {
        return new SymfonyStyle($input, $output);
    }

    /**
     * Prints a failure (code and static message) and returns the failure exit code.
     */
    public static function fail(SymfonyStyle $io, DnsKitException|ConcurrencyConflict $e): int
    {
        $io->error($e instanceof DnsKitException ? $e->errorCode() . ': ' . $e->getMessage() : ($e->committed ? 'CONFLICT_002' : 'CONFLICT_001') . ': ' . $e->getMessage());

        return Command::FAILURE;
    }
}

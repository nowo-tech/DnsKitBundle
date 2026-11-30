<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\Command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Schema\Column;
use Nowo\DnsKitBundle\Infrastructure\Dbal\TableNames;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function array_diff;
use function array_map;
use function array_values;
use function implode;
use function strtolower;
use function trim;

/**
 * `nowo:dns-kit:schema-check`: whether the kit's tables and columns exist on the configured connection (the bundle
 * ships no migrations; `docs/INSTALLATION.md` has the reference DDL). Exit 1 with the missing tables / columns.
 */
#[AsCommand(name: 'nowo:dns-kit:schema-check', description: 'Check that the DNS kit tables exist')]
final class SchemaCheckCommand extends Command
{
    /** The columns of each table (base name). */
    public const COLUMNS = [
        TableNames::CONNECTION => ['id', 'tenant_id', 'provider', 'label', 'label_key', 'slot', 'token_sealed', 'token_key_id', 'token_last4', 'provider_token_id', 'token_status', 'token_expires_on', 'scopes', 'accounts', 'checked_at', 'status', 'created_by', 'created_at', 'updated_by', 'updated_at', 'version'],
        TableNames::WRITE_LOG  => ['id', 'tenant_id', 'connection_id', 'action', 'provider_zone_id', 'provider_record_id', 'record_type', 'idempotency_key', 'request_hash', 'outcome', 'error_code', 'flag', 'actor_id', 'occurred_at'],
    ];

    /**
     * Builds the command.
     */
    public function __construct(private readonly Connection $connection, private readonly TableNames $tables)
    {
        parent::__construct();
    }

    /**
     * {@inheritDoc}
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io      = CommandSupport::style($input, $output);
        $missing = [];

        try {
            $manager = $this->connection->createSchemaManager();
            foreach (self::COLUMNS as $base => $columns) {
                $table = $this->tables->prefix . $base;
                if (!$manager->tablesExist([$table])) {
                    $missing[] = $table;

                    continue;
                }
                $present = array_map(static fn (Column $column): string => strtolower(trim($column->getName(), '`"[]')), array_values($manager->listTableColumns($table)));
                foreach (array_diff($columns, $present) as $column) {
                    $missing[] = $table . '.' . $column;
                }
            }
        } catch (DbalException) {
            $io->error('The database cannot be read.');

            return Command::FAILURE;
        }
        if ($missing !== []) {
            $io->error('Missing: ' . implode(', ', $missing) . ' (see docs/INSTALLATION.md).');

            return Command::FAILURE;
        }
        $io->success('The DNS kit schema is in place.');

        return Command::SUCCESS;
    }
}

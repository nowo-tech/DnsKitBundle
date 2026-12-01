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
 * `nowo:dns-kit:schema-check`: whether the kit's tables and columns exist on the configured connection (with
 * `snapshot.enabled`, the three snapshot tables too; the bundle ships no migrations; `docs/INSTALLATION.md` has the reference DDL). Exit 1 with the missing tables / columns.
 */
#[AsCommand(name: 'nowo:dns-kit:schema-check', description: 'Check that the DNS kit tables exist')]
final class SchemaCheckCommand extends Command
{
    /** The columns of each table (base name). */
    public const COLUMNS = [
        TableNames::CONNECTION => ['id', 'tenant_id', 'provider', 'label', 'label_key', 'slot', 'token_sealed', 'token_key_id', 'token_last4', 'provider_token_id', 'token_status', 'token_expires_on', 'scopes', 'accounts', 'checked_at', 'status', 'created_by', 'created_at', 'updated_by', 'updated_at', 'version'],
        TableNames::WRITE_LOG  => ['id', 'tenant_id', 'connection_id', 'action', 'provider_zone_id', 'provider_record_id', 'record_type', 'idempotency_key', 'request_hash', 'outcome', 'error_code', 'flag', 'actor_id', 'occurred_at'],
    ];

    /** The columns of the snapshot tables (0.2.0, `snapshot.enabled`). */
    public const SNAPSHOT_COLUMNS = [
        TableNames::ZONE_SNAPSHOT   => ['id', 'tenant_id', 'connection_id', 'provider_zone_id', 'name', 'name_key', 'status', 'paused', 'zone_type', 'plan_name', 'name_servers', 'original_name_servers', 'original_registrar', 'account_id', 'account_name', 'ssl_mode', 'registrar_expires_on', 'gaps', 'record_count', 'provider_created_on', 'provider_modified_on', 'activated_on', 'local_written_at', 'seen_generation', 'deleted_at', 'version'],
        TableNames::RECORD_SNAPSHOT => ['id', 'tenant_id', 'connection_id', 'zone_snapshot_id', 'provider_record_id', 'record_type', 'name', 'name_key', 'content', 'ttl', 'proxied', 'proxiable', 'priority', 'comment', 'provider_modified_on', 'local_written_at', 'seen_generation', 'version'],
        TableNames::REFRESH_STATE   => ['connection_id', 'tenant_id', 'status', 'generation', 'lease_until', 'lease_holder', 'last_attempt_at', 'last_success_at', 'last_error_code', 'last_error_at', 'last_error_detail', 'requested_at', 'zone_count', 'record_count', 'version'],
    ];

    /**
     * Builds the command.
     */
    public function __construct(private readonly Connection $connection, private readonly TableNames $tables, private readonly bool $snapshot = false)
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
            foreach ($this->snapshot ? self::COLUMNS + self::SNAPSHOT_COLUMNS : self::COLUMNS as $base => $columns) {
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

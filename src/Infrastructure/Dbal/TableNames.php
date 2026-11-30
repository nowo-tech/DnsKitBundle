<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Dbal;

/**
 * The bundle's table names with the configured prefix (`doctrine.table_prefix`, default `nowo_`, REQ-ORM-002). The
 * DBAL stores and the Doctrine mapping listener both use it.
 */
final readonly class TableNames
{
    /** Base name of the connections. */
    public const CONNECTION = 'dns_connection';

    /** Base name of the write log. */
    public const WRITE_LOG = 'dns_write_log';

    /**
     * @param string $prefix `^[a-z][a-z0-9_]{0,15}$` or empty (checked by the configuration)
     */
    public function __construct(public string $prefix = 'nowo_')
    {
    }

    /**
     * The prefixed connection table.
     */
    public function connection(): string
    {
        return $this->prefix . self::CONNECTION;
    }

    /**
     * The prefixed write-log table.
     */
    public function writeLog(): string
    {
        return $this->prefix . self::WRITE_LOG;
    }
}

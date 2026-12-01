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

    /** Base name of the zone snapshot (0.2.0). */
    public const ZONE_SNAPSHOT = 'dns_zone_snapshot';

    /** Base name of the record snapshot (0.2.0). */
    public const RECORD_SNAPSHOT = 'dns_record_snapshot';

    /** Base name of the refresh states (0.2.0). */
    public const REFRESH_STATE = 'dns_refresh_state';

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

    /**
     * The prefixed zone snapshot table.
     */
    public function zoneSnapshot(): string
    {
        return $this->prefix . self::ZONE_SNAPSHOT;
    }

    /**
     * The prefixed record snapshot table.
     */
    public function recordSnapshot(): string
    {
        return $this->prefix . self::RECORD_SNAPSHOT;
    }

    /**
     * The prefixed refresh state table.
     */
    public function refreshState(): string
    {
        return $this->prefix . self::REFRESH_STATE;
    }
}

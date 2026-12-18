<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Settings;

use function array_key_exists;
use function in_array;
use function is_bool;
use function is_int;
use function is_string;
use function max;
use function min;
use function preg_match;

/**
 * The kit-wide settings in force for one call (REQ-RUNTIME-004, contract section 15): typed, clamped and validated in
 * the bundle whatever the provider served (rule 9). An invalid or missing value gives the default, except three
 * safeguards that fail closed when invalid: `outbound.enabled` (off), `audit.fail_mode` (strict) and
 * `zone_delete.require_no_records` (on). Tenant tokens are
 * never settings (F9).
 *
 * {@see self::definitions()} declares every setting (rule 5); `docs/CONFIGURATION.md` repeats the table and a test
 * keeps both in step.
 */
final readonly class DnsKitSettings
{
    /** Audit failures are logged (the provider change already happened). */
    public const AUDIT_LOG = 'log';

    /** Audit failures are rethrown. */
    public const AUDIT_STRICT = 'strict';

    /**
     * Use {@see self::fromArray()} or {@see self::defaults()}.
     */
    public function __construct(
        public bool $outboundEnabled = true,
        public int $timeout = 10,
        public int $maxDuration = 20,
        public int $maxResponseBytes = 8388608,
        public int $retries = 2,
        public int $maxBackoffSeconds = 60,
        public int $maxConnectionsPerTenant = 10,
        public bool $requireNoRecords = false,
        public string $auditFailMode = self::AUDIT_LOG,
        public int $maxRequestsPerSecond = 3,
        public int $maxZonesPerConnection = 1000,
        public int $maxRecordsPerZone = 10000,
        public int $tombstoneDays = 30,
        public int $staleAfterHours = 24,
        public int $debounceSeconds = 20,
        public int $leaseSeconds = 300,
    ) {
    }

    /**
     * The defaults.
     */
    public static function defaults(): self
    {
        return new self();
    }

    /**
     * Settings from raw values keyed like {@see self::definitions()} (`outbound.timeout`, ...): integers clamped to
     * their range, wrong types replaced by the default, `outbound.enabled` off and `audit.fail_mode` strict when
     * invalid, `zone_delete.require_no_records` on when invalid (a deletion guard fails closed, ZFN-L3). Unknown keys
     * are ignored.
     *
     * @param array<string, mixed> $raw
     */
    public static function fromArray(array $raw): self
    {
        $defs = [];
        foreach (self::definitions() as $definition) {
            $defs[$definition->key] = $definition;
        }

        $enabled = !array_key_exists('outbound.enabled', $raw) ? true : self::bool($raw['outbound.enabled']);
        $mode    = $raw['audit.fail_mode'] ?? self::AUDIT_LOG;

        return new self(
            $enabled === true,
            self::int($raw, $defs['outbound.timeout']),
            self::int($raw, $defs['outbound.max_duration']),
            self::int($raw, $defs['outbound.max_response_bytes']),
            self::int($raw, $defs['outbound.retries']),
            self::int($raw, $defs['outbound.max_backoff_seconds']),
            self::int($raw, $defs['limits.max_connections_per_tenant']),
            self::bool($raw['zone_delete.require_no_records'] ?? false) ?? true,
            is_string($mode) && in_array($mode, [self::AUDIT_LOG, self::AUDIT_STRICT], true) ? $mode : self::AUDIT_STRICT,
            self::int($raw, $defs['outbound.max_requests_per_second']),
            self::int($raw, $defs['limits.max_zones_per_connection']),
            self::int($raw, $defs['limits.max_records_per_zone']),
            self::int($raw, $defs['snapshot.tombstone_days']),
            self::int($raw, $defs['snapshot.stale_after_hours']),
            self::int($raw, $defs['refresh.debounce_seconds']),
            self::int($raw, $defs['refresh.lease_seconds']),
        );
    }

    /**
     * The values keyed like {@see self::definitions()} (runtime settings only).
     *
     * @return array<string, bool|int|string>
     */
    public function toArray(): array
    {
        return [
            'outbound.enabled'                  => $this->outboundEnabled,
            'outbound.timeout'                  => $this->timeout,
            'outbound.max_duration'             => $this->maxDuration,
            'outbound.max_response_bytes'       => $this->maxResponseBytes,
            'outbound.retries'                  => $this->retries,
            'outbound.max_backoff_seconds'      => $this->maxBackoffSeconds,
            'limits.max_connections_per_tenant' => $this->maxConnectionsPerTenant,
            'zone_delete.require_no_records'    => $this->requireNoRecords,
            'audit.fail_mode'                   => $this->auditFailMode,
            'outbound.max_requests_per_second'  => $this->maxRequestsPerSecond,
            'limits.max_zones_per_connection'   => $this->maxZonesPerConnection,
            'limits.max_records_per_zone'       => $this->maxRecordsPerZone,
            'snapshot.tombstone_days'           => $this->tombstoneDays,
            'snapshot.stale_after_hours'        => $this->staleAfterHours,
            'refresh.debounce_seconds'          => $this->debounceSeconds,
            'refresh.lease_seconds'             => $this->leaseSeconds,
        ];
    }

    /**
     * Every setting of the kit (REQ-RUNTIME-004 rule 5), runtime and env-only, in the order of
     * `docs/CONFIGURATION.md`.
     *
     * @return list<SettingDefinition>
     */
    public static function definitions(): array
    {
        $int = SettingDefinition::INT;

        return [
            new SettingDefinition('outbound.enabled', SettingDefinition::BOOL, true, false, true, description: 'Kill switch of every provider call (security control; invalid = off).'),
            new SettingDefinition('outbound.timeout', $int, 10, false, false, 1, 60, description: 'Idle timeout of one provider call, seconds.'),
            new SettingDefinition('outbound.max_duration', $int, 20, false, false, 1, 120, description: 'Total duration cap of one provider call, seconds.'),
            new SettingDefinition('outbound.max_response_bytes', $int, 8388608, false, false, 65536, 67108864, description: 'Largest decoded provider body, bytes.'),
            new SettingDefinition('outbound.retries', $int, 2, false, false, 0, 5, description: 'Retries of a transient failure or a 429 (console and Messenger only; never in a web request).'),
            new SettingDefinition('outbound.max_backoff_seconds', $int, 60, false, false, 0, 300, description: 'Longest wait before a retry, seconds; a longer Retry-After fails at once.'),
            new SettingDefinition('limits.max_connections_per_tenant', $int, 10, false, false, 1, 100, description: 'Connections a tenant may hold.'),
            new SettingDefinition('zone_delete.require_no_records', SettingDefinition::BOOL, false, false, false, description: 'Refuse to delete a zone that still has records of any type (invalid = on).'),
            new SettingDefinition('audit.fail_mode', SettingDefinition::ENUM, self::AUDIT_LOG, false, false, choices: [self::AUDIT_LOG, self::AUDIT_STRICT], description: 'What an audit failure after a provider write does (invalid = strict).'),
            new SettingDefinition('outbound.max_requests_per_second', $int, 3, false, false, 1, 20, description: 'Provider calls per second of one refresh run (pacing per connection; the provider\'s 429 stays the authority).'),
            new SettingDefinition('limits.max_zones_per_connection', $int, 1000, false, false, 1, 10000, description: 'Zones a refresh reads from one connection; more fails the run (DNS_012).'),
            new SettingDefinition('limits.max_records_per_zone', $int, 10000, false, false, 1, 100000, description: 'Records a refresh reads from one zone; more fails the run (DNS_012).'),
            new SettingDefinition('snapshot.tombstone_days', $int, 30, false, false, 0, 365, description: 'Days a deleted zone stays in the snapshot as a tombstone before snapshot:purge removes it.'),
            new SettingDefinition('snapshot.stale_after_hours', $int, 24, false, false, 1, 720, description: 'Hours after the last successful refresh when the UI marks a connection\'s snapshot as stale.'),
            new SettingDefinition('refresh.debounce_seconds', $int, 20, false, false, 0, 600, description: 'Window in which more refresh requests for one connection send no new message.'),
            new SettingDefinition('refresh.lease_seconds', $int, 300, false, false, 60, 3600, description: 'Lease of a refresh run; extended while the run makes progress, taken over once expired.'),
            new SettingDefinition('outbound.backoff', SettingDefinition::ENUM, 'auto', false, true, choices: ['auto', 'always', 'never'], description: 'When a run may wait and retry: auto (cli SAPI only), always, never (bootstrap; never for RoadRunner / Swoole / ReactPHP hosts).'),
            new SettingDefinition('secrets.keys', SettingDefinition::OTHER, null, true, true, description: 'Sodium root keys: key id => base64 of 32 bytes (environment only).'),
            new SettingDefinition('secrets.current_key_id', SettingDefinition::OTHER, null, true, true, description: 'Key id that seals new tokens (environment only).'),
            new SettingDefinition('secrets.box', SettingDefinition::OTHER, null, false, true, description: 'Service id of a DnsSecretBoxInterface (bootstrap).'),
            new SettingDefinition('secrets.doctrine_encrypt', SettingDefinition::OTHER, null, false, true, description: 'DoctrineEncrypt bridge profile and key ids (bootstrap).'),
            new SettingDefinition('doctrine', SettingDefinition::OTHER, null, false, true, description: 'Entity manager, table prefix and mapping kind (bootstrap).'),
            new SettingDefinition('providers.cloudflare.enabled', SettingDefinition::BOOL, true, false, true, description: 'Registers the Cloudflare adapter (bootstrap).'),
            new SettingDefinition('providers.cloudflare.http_client', SettingDefinition::OTHER, null, false, true, description: 'Service id of the HTTP client the Cloudflare adapter sends through (0.3.1; bootstrap; null: its own client nowo_dns_kit.http_client).'),
            new SettingDefinition('security', SettingDefinition::OTHER, null, false, true, description: 'Role lists of the default access checker (REQ-UI-002; bootstrap).'),
            new SettingDefinition('audit.sink', SettingDefinition::OTHER, null, false, true, description: 'Service id of a DnsAuditSinkInterface (bootstrap).'),
            new SettingDefinition('audit.auditkit', SettingDefinition::BOOL, true, false, true, description: 'Use the AuditKit bridge when AuditKit is installed (bootstrap).'),
            new SettingDefinition('gate', SettingDefinition::OTHER, null, false, true, description: 'Service id of a DnsTenantGateInterface (bootstrap).'),
            new SettingDefinition('tenant_resolver', SettingDefinition::OTHER, null, false, true, description: 'Service id of a DnsTenantResolverInterface (bootstrap).'),
            new SettingDefinition('actor_resolver', SettingDefinition::OTHER, null, false, true, description: 'Service id of a DnsActorResolverInterface (bootstrap).'),
            new SettingDefinition('settings_provider', SettingDefinition::OTHER, null, false, true, description: 'Service id of a DnsKitSettingsProviderInterface (bootstrap).'),
            new SettingDefinition('instance_settings.enabled', SettingDefinition::BOOL, false, false, true, description: 'Serve the runtime settings from the Instance Settings section "dns_kit" (bootstrap).'),
            new SettingDefinition('snapshot.enabled', SettingDefinition::BOOL, false, false, true, description: 'Maps the snapshot tables and registers the refresh, the reader and their commands (bootstrap).'),
            new SettingDefinition('refresh.queue', SettingDefinition::ENUM, 'auto', false, true, choices: ['auto', 'messenger', 'none'], description: 'Where a refresh request goes: Messenger (auto when a message bus exists) or none (the next console or scheduled run picks it up; bootstrap).'),
            new SettingDefinition('refresh.scheduler', SettingDefinition::OTHER, null, false, true, description: 'Scheduler bridge: enabled and cron of the schedule "nowo_dns_kit" (bootstrap).'),
            new SettingDefinition('ui', SettingDefinition::OTHER, null, false, true, description: 'Optional UiKit pages: enabled and path_prefix (bootstrap).'),
        ];
    }

    /**
     * The runtime (database-capable) definitions.
     *
     * @return list<SettingDefinition>
     */
    public static function runtimeDefinitions(): array
    {
        $runtime = [];
        foreach (self::definitions() as $definition) {
            if ($definition->isRuntime()) {
                $runtime[] = $definition;
            }
        }

        return $runtime;
    }

    /**
     * An integer from the raw values, clamped to the definition's range; the default when missing or not an integer.
     *
     * @param array<string, mixed> $raw
     */
    private static function int(array $raw, SettingDefinition $definition): int
    {
        $value   = $raw[$definition->key] ?? null;
        $default = is_int($definition->default) ? $definition->default : 0;
        if (is_string($value) && preg_match('/\A-?[0-9]{1,10}\z/D', $value) === 1) {
            $value = (int) $value;
        }
        if (!is_int($value)) {
            return $default;
        }

        return max($definition->min ?? $value, min($definition->max ?? $value, $value));
    }

    /**
     * A boolean from a raw value (`true` / `false`, 1 / 0, "1" / "0", "true" / "false"); null when invalid.
     */
    private static function bool(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return match ($value) {
            1, '1', 'true'  => true,
            0, '0', 'false' => false,
            default         => null,
        };
    }
}

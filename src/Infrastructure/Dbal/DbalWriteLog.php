<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Dbal;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Nowo\DnsKitBundle\Domain\Enum\DnsAction;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Enum\WriteOutcome;
use Nowo\DnsKitBundle\Domain\Model\WriteLogEntry;
use Nowo\DnsKitBundle\Domain\Port\DnsWriteLogInterface;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\IdempotencyKey;
use Nowo\DnsKitBundle\Domain\Value\ProviderRecordId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

/**
 * {@see DnsWriteLogInterface} on DBAL (table `<prefix>dns_write_log`). The idempotency key is unique per tenant (a
 * NULL key is not unique on any platform); a reservation is an insert under a savepoint, so a duplicate never aborts
 * the caller's transaction; a stale pending row is taken over by one conditional update. Rows read by key are
 * re-checked byte for byte (REQ-SEC-006). Stateless.
 */
final readonly class DbalWriteLog implements DnsWriteLogInterface
{
    /** The columns read into an entry. */
    private const COLUMNS = 'id, tenant_id, connection_id, action, provider_zone_id, provider_record_id, record_type, idempotency_key, request_hash, outcome, error_code, flag, actor_id, occurred_at';

    /**
     * Wires the connection.
     */
    public function __construct(private Connection $connection, private TableNames $tables)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function reserve(WriteLogEntry $entry, DateTimeImmutable $staleBefore): ?WriteLogEntry
    {
        $key = $entry->idempotencyKey;
        $this->connection->createSavepoint('nowo_dns_kit_reserve');

        try {
            $this->connection->insert($this->tables->writeLog(), $this->row($entry));
            $this->connection->releaseSavepoint('nowo_dns_kit_reserve');

            return null;
        } catch (UniqueConstraintViolationException $e) {
            $this->connection->rollbackSavepoint('nowo_dns_kit_reserve');
            if (!$key instanceof IdempotencyKey) {
                throw $e;
            }
        }

        $taken = $this->connection->executeStatement(
            'UPDATE ' . $this->tables->writeLog() . ' SET id = ?, connection_id = ?, actor_id = ?, occurred_at = ?'
            . ' WHERE tenant_id = ? AND idempotency_key = ? AND request_hash = ? AND outcome = ? AND occurred_at < ?',
            [$entry->id, $entry->connection->value, $entry->actor?->value, DbalValues::instant($entry->occurredAt), $entry->tenant->value, $key->value, $entry->requestHash, WriteOutcome::Pending->value, DbalValues::instant($staleBefore)],
        );
        if ($taken === 1) {
            return null;
        }

        return $this->findByKey($entry->tenant, $key);
    }

    /**
     * {@inheritDoc}
     */
    public function finish(WriteLogEntry $entry): bool
    {
        return $this->connection->update($this->tables->writeLog(), [
            'provider_zone_id'   => $entry->zoneId?->value,
            'provider_record_id' => $entry->recordId?->value,
            'record_type'        => $entry->recordType?->value,
            'outcome'            => $entry->outcome->value,
            'error_code'         => $entry->errorCode,
            'flag'               => $entry->flag,
            'occurred_at'        => DbalValues::instant($entry->occurredAt),
        ], ['id' => $entry->id, 'tenant_id' => $entry->tenant->value, 'outcome' => WriteOutcome::Pending->value]) === 1;
    }

    /**
     * {@inheritDoc}
     */
    public function release(WriteLogEntry $entry): bool
    {
        return $this->connection->delete($this->tables->writeLog(), ['id' => $entry->id, 'tenant_id' => $entry->tenant->value, 'outcome' => WriteOutcome::Pending->value]) === 1;
    }

    /**
     * {@inheritDoc}
     */
    public function append(WriteLogEntry $entry): void
    {
        $this->connection->insert($this->tables->writeLog(), $this->row($entry));
    }

    /**
     * {@inheritDoc}
     */
    public function findByKey(TenantRef $tenant, IdempotencyKey $key): ?WriteLogEntry
    {
        $row = $this->connection->fetchAssociative('SELECT ' . self::COLUMNS . ' FROM ' . $this->tables->writeLog() . ' WHERE tenant_id = ? AND idempotency_key = ?', [$tenant->value, $key->value]);
        if ($row === false || ($row['tenant_id'] ?? null) !== $tenant->value || ($row['idempotency_key'] ?? null) !== $key->value) {
            return null;
        }

        return $this->hydrate($row);
    }

    /**
     * The column values of an entry.
     *
     * @return array<string, string|null>
     */
    private function row(WriteLogEntry $entry): array
    {
        return [
            'id'                 => $entry->id,
            'tenant_id'          => $entry->tenant->value,
            'connection_id'      => $entry->connection->value,
            'action'             => $entry->action->value,
            'provider_zone_id'   => $entry->zoneId?->value,
            'provider_record_id' => $entry->recordId?->value,
            'record_type'        => $entry->recordType?->value,
            'idempotency_key'    => $entry->idempotencyKey?->value,
            'request_hash'       => $entry->requestHash,
            'outcome'            => $entry->outcome->value,
            'error_code'         => $entry->errorCode,
            'flag'               => $entry->flag,
            'actor_id'           => $entry->actor?->value,
            'occurred_at'        => DbalValues::instant($entry->occurredAt),
        ];
    }

    /**
     * An entry from a row.
     *
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): WriteLogEntry
    {
        $zone   = DbalValues::string($row['provider_zone_id'] ?? null);
        $record = DbalValues::string($row['provider_record_id'] ?? null);
        $type   = DbalValues::string($row['record_type'] ?? null);
        $key    = DbalValues::string($row['idempotency_key'] ?? null);
        $actor  = DbalValues::string($row['actor_id'] ?? null);

        return new WriteLogEntry(
            DbalValues::string($row['id'] ?? null) ?? '',
            new TenantRef(DbalValues::string($row['tenant_id'] ?? null) ?? ''),
            new ConnectionId(DbalValues::string($row['connection_id'] ?? null) ?? ''),
            DnsAction::tryFrom(DbalValues::string($row['action'] ?? null) ?? '') ?? DnsAction::RecordUpdated,
            $zone !== null ? new ProviderZoneId($zone) : null,
            $record !== null ? new ProviderRecordId($record) : null,
            $type !== null ? RecordType::tryFrom($type) : null,
            $key !== null ? new IdempotencyKey($key) : null,
            DbalValues::string($row['request_hash'] ?? null),
            WriteOutcome::tryFrom(DbalValues::string($row['outcome'] ?? null) ?? '') ?? WriteOutcome::Failed,
            DbalValues::string($row['error_code'] ?? null),
            DbalValues::string($row['flag'] ?? null),
            $actor !== null ? new ActorRef($actor) : null,
            DbalValues::readInstant($row['occurred_at'] ?? null) ?? new DateTimeImmutable('@0'),
        );
    }
}

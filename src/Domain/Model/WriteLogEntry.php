<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Model;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Domain\Enum\DnsAction;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Enum\WriteOutcome;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\IdempotencyKey;
use Nowo\DnsKitBundle\Domain\Value\ProviderRecordId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

/**
 * One row of the write log (table `<prefix>dns_write_log`, Q-DNS-11): a compact trail of provider writes (ids, action,
 * type, outcome, error code; never a value or a token) that doubles as the idempotency store. With a key, the row is
 * reserved `pending` before the provider call; `requestHash` (SHA-256 of the canonical request) refuses a key reused
 * for another request. `flag` is `already_existed` or `already_gone` for an idempotent mapping.
 */
final readonly class WriteLogEntry
{
    /** Flag of a create that found its target already there. */
    public const ALREADY_EXISTED = 'already_existed';

    /** Flag of a delete whose target was already gone. */
    public const ALREADY_GONE = 'already_gone';

    /**
     * Holds the row.
     */
    public function __construct(
        public string $id,
        public TenantRef $tenant,
        public ConnectionId $connection,
        public DnsAction $action,
        public ?ProviderZoneId $zoneId,
        public ?ProviderRecordId $recordId,
        public ?RecordType $recordType,
        public ?IdempotencyKey $idempotencyKey,
        public ?string $requestHash,
        public WriteOutcome $outcome,
        public ?string $errorCode,
        public ?string $flag,
        public ?ActorRef $actor,
        public DateTimeImmutable $occurredAt,
    ) {
    }

    /**
     * A copy with the final outcome (ids and type kept when not given).
     */
    public function finished(WriteOutcome $outcome, ?ProviderZoneId $zoneId, ?ProviderRecordId $recordId, ?string $errorCode, ?string $flag, DateTimeImmutable $now, ?RecordType $recordType = null): self
    {
        return new self($this->id, $this->tenant, $this->connection, $this->action, $zoneId ?? $this->zoneId, $recordId ?? $this->recordId, $recordType ?? $this->recordType, $this->idempotencyKey, $this->requestHash, $outcome, $errorCode, $flag, $this->actor, $now);
    }
}

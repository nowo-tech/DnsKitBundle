<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Application;

use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Dto\DnsRecord;
use Nowo\DnsKitBundle\Domain\Dto\Page;
use Nowo\DnsKitBundle\Domain\Dto\RecordInput;
use Nowo\DnsKitBundle\Domain\Dto\RecordPatch;
use Nowo\DnsKitBundle\Domain\Dto\RecordWriteResult;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\ProviderRecordId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\TransactionContract\ConcurrencyConflict;

/**
 * Records of a zone (contract section 8). Permissions: `View`, `Create`, `Edit`, `Delete`. `$expectedVersion` is
 * reserved for the 0.2.0 snapshot and must be null in 0.1.0.
 */
interface DnsRecordServiceInterface
{
    /**
     * One page of the zone's records, live.
     *
     * @throws DnsKitException
     *
     * @return Page<DnsRecord>
     */
    public function listLive(DnsCommandContext $context, ConnectionId $connection, ProviderZoneId $zone, ?string $cursor = null, ?RecordType $type = null): Page;

    /**
     * Creates a record (an identical existing one is returned as created, `alreadyExisted`).
     *
     * @throws DnsKitException
     * @throws ConcurrencyConflict `CONFLICT_002` when the provider changed but the bookkeeping could not commit
     */
    public function create(DnsCommandContext $context, ConnectionId $connection, ProviderZoneId $zone, RecordInput $input): RecordWriteResult;

    /**
     * Changes a record (type and name are immutable).
     *
     * @throws DnsKitException
     * @throws ConcurrencyConflict
     */
    public function update(DnsCommandContext $context, ConnectionId $connection, ProviderZoneId $zone, ProviderRecordId $record, RecordPatch $patch, ?int $expectedVersion = null): RecordWriteResult;

    /**
     * Deletes a record (already gone is a success, `alreadyGone`).
     *
     * @throws DnsKitException
     * @throws ConcurrencyConflict
     */
    public function delete(DnsCommandContext $context, ConnectionId $connection, ProviderZoneId $zone, ProviderRecordId $record, ?int $expectedVersion = null): RecordWriteResult;
}

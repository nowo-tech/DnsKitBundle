<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Application;

use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Dto\Page;
use Nowo\DnsKitBundle\Domain\Dto\Zone;
use Nowo\DnsKitBundle\Domain\Dto\ZoneDeletion;
use Nowo\DnsKitBundle\Domain\Dto\ZoneDetails;
use Nowo\DnsKitBundle\Domain\Dto\ZoneWriteResult;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\ProviderAccountId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\ZoneName;
use Nowo\TransactionContract\ConcurrencyConflict;

/**
 * Zones of a connection (contract section 8). Live reads call the provider (console, debug and 0.1.0 hosts; the
 * 0.2.0 snapshot reader serves pages). Permissions: `View`, `Create`, `Delete`.
 */
interface DnsZoneServiceInterface
{
    /**
     * One page of the connection's zones, live.
     *
     * @throws DnsKitException
     *
     * @return Page<Zone>
     */
    public function listLive(DnsCommandContext $context, ConnectionId $connection, ?string $cursor = null): Page;

    /**
     * One zone with its optional enrichments, live.
     *
     * @throws DnsKitException `DNS_002` when the connection's token cannot see it
     */
    public function details(DnsCommandContext $context, ConnectionId $connection, ProviderZoneId $zone): ZoneDetails;

    /**
     * Creates a zone; the account is picked when the token sees exactly one.
     *
     * @throws DnsKitException
     * @throws ConcurrencyConflict `CONFLICT_002` when the provider changed but the bookkeeping could not commit
     */
    public function create(DnsCommandContext $context, ConnectionId $connection, ZoneName $name, ?ProviderAccountId $account = null): ZoneWriteResult;

    /**
     * Deletes a zone after checking the typed name against the provider's zone name (Q-DNS-3). `$expectedVersion` is
     * reserved for the 0.2.0 snapshot and must be null in 0.1.0.
     *
     * @throws DnsKitException `DNS_011` when the typed name does not match
     * @throws ConcurrencyConflict
     */
    public function delete(DnsCommandContext $context, ConnectionId $connection, ProviderZoneId $zone, ZoneDeletion $deletion, ?int $expectedVersion = null): ZoneWriteResult;
}

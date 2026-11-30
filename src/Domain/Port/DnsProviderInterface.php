<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Port;

use Nowo\DnsKitBundle\Domain\Dto\CreatedZone;
use Nowo\DnsKitBundle\Domain\Dto\DnsRecord;
use Nowo\DnsKitBundle\Domain\Dto\Page;
use Nowo\DnsKitBundle\Domain\Dto\ProviderAccount;
use Nowo\DnsKitBundle\Domain\Dto\ProviderCapabilities;
use Nowo\DnsKitBundle\Domain\Dto\RecordInput;
use Nowo\DnsKitBundle\Domain\Dto\RecordPatch;
use Nowo\DnsKitBundle\Domain\Dto\TokenCheck;
use Nowo\DnsKitBundle\Domain\Dto\Zone;
use Nowo\DnsKitBundle\Domain\Dto\ZoneDetails;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Value\DnsApiToken;
use Nowo\DnsKitBundle\Domain\Value\ProviderAccountId;
use Nowo\DnsKitBundle\Domain\Value\ProviderKey;
use Nowo\DnsKitBundle\Domain\Value\ProviderRecordId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\RecordName;
use Nowo\DnsKitBundle\Domain\Value\ZoneName;
use SensitiveParameter;

/**
 * A DNS provider (contract section 7.1, Q-DNS-5), tagged `nowo_dns_kit.provider`. Every method throws only
 * {@see DnsKitException} subclasses; the token is used for the call and never kept. Later adapters prove conformance
 * with `Nowo\DnsKitBundle\Testing\DnsProviderContractTestCase`.
 *
 * 0.1.0 adds {@see self::findZone()} and {@see self::findRecord()} to the contract's list: before the 0.2.0 snapshot,
 * the services check a zone or record id against the provider (contract section 8) and need the previous values of a
 * record for the events (section 13).
 */
interface DnsProviderInterface
{
    /**
     * The adapter's key (`cloudflare`).
     */
    public function key(): ProviderKey;

    /**
     * What the provider supports.
     */
    public function capabilities(): ProviderCapabilities;

    /**
     * Checks the token and derives its scopes (contract F1). Never throws for a token the provider refuses: the
     * status is Invalid.
     *
     * @throws DnsKitException a rate limit or an unavailable provider
     */
    public function verifyToken(#[SensitiveParameter] DnsApiToken $token): TokenCheck;

    /**
     * The accounts the token reaches.
     *
     * @throws DnsKitException
     *
     * @return list<ProviderAccount>
     */
    public function listAccounts(#[SensitiveParameter] DnsApiToken $token): array;

    /**
     * One page of zones, optionally filtered by exact name.
     *
     * @param string|null $cursor opaque, from the previous page
     *
     * @throws DnsKitException
     *
     * @return Page<Zone>
     */
    public function listZones(#[SensitiveParameter] DnsApiToken $token, ?string $cursor = null, ?ZoneName $name = null): Page;

    /**
     * The optional enrichments of a zone (contract F3): gaps are reported, never thrown for a missing scope.
     *
     * @throws DnsKitException
     */
    public function zoneDetails(#[SensitiveParameter] DnsApiToken $token, Zone $zone): ZoneDetails;

    /**
     * One page of the zone's records of the managed types, optionally of one type.
     *
     * @param string|null $cursor opaque, from the previous page
     *
     * @throws DnsKitException
     *
     * @return Page<DnsRecord>
     */
    public function listRecords(#[SensitiveParameter] DnsApiToken $token, ProviderZoneId $zone, ?string $cursor = null, ?RecordType $type = null): Page;

    /**
     * Creates a zone in the account; the result carries the name servers.
     *
     * @throws DnsKitException `DNS_007` when the zone already exists
     */
    public function createZone(#[SensitiveParameter] DnsApiToken $token, ProviderAccountId $account, ZoneName $name): CreatedZone;

    /**
     * Deletes a zone at once (the provider has no undo).
     *
     * @throws DnsKitException `DNS_002` when it does not exist
     */
    public function deleteZone(#[SensitiveParameter] DnsApiToken $token, ProviderZoneId $zone): void;

    /**
     * Creates a record.
     *
     * @throws DnsKitException `DNS_007` when an identical record exists
     */
    public function createRecord(#[SensitiveParameter] DnsApiToken $token, ProviderZoneId $zone, RecordInput $input): DnsRecord;

    /**
     * Changes the patch's fields of a record.
     *
     * @throws DnsKitException
     */
    public function updateRecord(#[SensitiveParameter] DnsApiToken $token, ProviderZoneId $zone, ProviderRecordId $record, RecordPatch $patch): DnsRecord;

    /**
     * Deletes a record.
     *
     * @throws DnsKitException `DNS_002` when it does not exist
     */
    public function deleteRecord(#[SensitiveParameter] DnsApiToken $token, ProviderZoneId $zone, ProviderRecordId $record): void;

    /**
     * The zone of that exact name, or null (idempotent retries, contract section 11.2).
     *
     * @throws DnsKitException
     */
    public function findZoneByName(#[SensitiveParameter] DnsApiToken $token, ZoneName $name): ?Zone;

    /**
     * The records of that exact type and name (idempotent retries).
     *
     * @throws DnsKitException
     *
     * @return list<DnsRecord>
     */
    public function findRecords(#[SensitiveParameter] DnsApiToken $token, ProviderZoneId $zone, RecordType $type, RecordName $name): array;

    /**
     * The zone of that id, or null when the token cannot see it (0.1.0 addition).
     *
     * @throws DnsKitException
     */
    public function findZone(#[SensitiveParameter] DnsApiToken $token, ProviderZoneId $zone): ?Zone;

    /**
     * The record of that id in the zone, or null when the token cannot see it or its type is not managed (0.1.0
     * addition).
     *
     * @throws DnsKitException
     */
    public function findRecord(#[SensitiveParameter] DnsApiToken $token, ProviderZoneId $zone, ProviderRecordId $record): ?DnsRecord;
}

<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Application;

use Nowo\DnsKitBundle\Domain\Dto\CreatedZone;
use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Dto\DnsRecord;
use Nowo\DnsKitBundle\Domain\Dto\Page;
use Nowo\DnsKitBundle\Domain\Dto\Zone;
use Nowo\DnsKitBundle\Domain\Dto\ZoneDeletion;
use Nowo\DnsKitBundle\Domain\Dto\ZoneDetails;
use Nowo\DnsKitBundle\Domain\Dto\ZoneWriteResult;
use Nowo\DnsKitBundle\Domain\Enum\DnsAction;
use Nowo\DnsKitBundle\Domain\Enum\DnsPermission;
use Nowo\DnsKitBundle\Domain\Enum\DnsScope;
use Nowo\DnsKitBundle\Domain\Event\DnsZoneCreated;
use Nowo\DnsKitBundle\Domain\Event\DnsZoneDeleted;
use Nowo\DnsKitBundle\Domain\Exception\DnsAlreadyExistsException;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;
use Nowo\DnsKitBundle\Domain\Exception\DnsProviderResponseException;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use Nowo\DnsKitBundle\Domain\Exception\StaleDnsRecordException;
use Nowo\DnsKitBundle\Domain\Exception\ZoneDeletionNotConfirmedException;
use Nowo\DnsKitBundle\Domain\Model\ConnectionRecord;
use Nowo\DnsKitBundle\Domain\Model\WriteLogEntry;
use Nowo\DnsKitBundle\Domain\Port\DnsKitSettingsProviderInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsProviderInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsSnapshotStoreInterface;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\DnsApiToken;
use Nowo\DnsKitBundle\Domain\Value\DnsSubjectRef;
use Nowo\DnsKitBundle\Domain\Value\ProviderAccountId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\ZoneName;
use Nowo\TransactionContract\ConcurrencyConflict;
use Psr\Clock\ClockInterface;
use SensitiveParameter;

use function count;

/**
 * {@see DnsZoneServiceInterface}: guard, connection by `(tenant, id)`, token opened for the call, provider call outside
 * any unit, then the write-log unit and the event (contract sections 8, 11). Stateless.
 */
final readonly class DnsZoneService implements DnsZoneServiceInterface
{
    /**
     * Wires the collaborators.
     */
    public function __construct(
        private DnsKitGuard $guard,
        private ProviderRegistry $providers,
        private ConnectionAccess $access,
        private DnsWriteExecutor $writes,
        private DnsKitSettingsProviderInterface $settings,
        private ClockInterface $clock,
        private ?DnsSnapshotStoreInterface $snapshot = null,
        private ?DnsSnapshotRefresher $refresher = null,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function listLive(DnsCommandContext $context, ConnectionId $connection, ?string $cursor = null): Page
    {
        $this->guard->authorize($context, DnsPermission::View, new DnsSubjectRef($connection));
        $record = $this->access->loadActive($context, $connection);
        $this->writes->assertNoTransaction();
        $page  = $this->providers->get($record->provider)->listZones($this->access->open($record), $cursor);
        $zones = [];
        foreach ($page->items as $zone) {
            // Zone-level denies apply to the live list too (ZGB-L4), like the snapshot reader's.
            if ($this->guard->permits($context, DnsPermission::View, new DnsSubjectRef($connection, $zone->id))) {
                $zones[] = $zone;
            }
        }

        return new Page($zones, $page->nextCursor, $page->total);
    }

    /**
     * {@inheritDoc}
     */
    public function details(DnsCommandContext $context, ConnectionId $connection, ProviderZoneId $zone): ZoneDetails
    {
        $this->guard->authorize($context, DnsPermission::View, new DnsSubjectRef($connection, $zone));
        $record = $this->access->loadActive($context, $connection);
        $this->writes->assertNoTransaction();
        $provider = $this->providers->get($record->provider);
        $token    = $this->access->open($record);
        $found    = $provider->findZone($token, $zone) ?? throw new DnsNotFoundException();

        return $provider->zoneDetails($token, $found);
    }

    /**
     * {@inheritDoc}
     */
    public function create(DnsCommandContext $context, ConnectionId $connection, ZoneName $name, ?ProviderAccountId $account = null): ZoneWriteResult
    {
        $this->guard->authorize($context, DnsPermission::Create, new DnsSubjectRef($connection));
        $record = $this->access->loadActive($context, $connection);
        $this->writes->assertNoTransaction();
        $provider = $this->providers->get($record->provider);
        $token    = $this->access->open($record);
        $account  = $this->account($record, $provider, $token, $account);

        $ticket = $this->writes->begin($context, $record, DnsAction::ZoneCreated, null, null, null, DnsWriteExecutor::requestHash(['zone_created', $connection->value, $account->value, $name->value]));
        if ($ticket->replay instanceof WriteLogEntry) {
            return new ZoneWriteResult(DnsAction::ZoneCreated, $ticket->replay->zoneId ?? throw new DnsProviderResponseException(), null, null, $ticket->replay->flag === WriteLogEntry::ALREADY_EXISTED, false, true, true);
        }

        $already = false;

        try {
            try {
                $created = $provider->createZone($token, $account, $name);
            } catch (DnsAlreadyExistsException $e) {
                $found = $provider->findZoneByName($token, $name);
                if (!$found instanceof Zone || !$found->accountId->equals($account)) {
                    throw $e;
                }
                $created = new CreatedZone($found, $found->nameServers);
                $already = true;
            }
        } catch (DnsKitException $e) {
            $e = DnsWriteExecutor::scoped($e, DnsScope::ZoneEdit);
            $this->writes->fail($ticket, $e);

            throw $e;
        }

        $snapshot = $this->snapshot;
        // @igor-ignore - a DBAL store write inside the unit (one call per attempt), not a change of the service.
        $conflict = $this->writes->succeed($ticket, $created->zone->id, null, $already ? WriteLogEntry::ALREADY_EXISTED : null, null, $snapshot instanceof DnsSnapshotStoreInterface ? fn () => $snapshot->writeZone($context->tenant, $connection, $created->zone, $this->clock->now()) : null);
        $this->writes->publish(new DnsZoneCreated($context->tenant, $context->actor, $connection, $this->clock->now(), $created->zone->id, $created->zone->name, $created->nameServers, $already, !$conflict instanceof ConcurrencyConflict));
        $this->refresher?->followUp($context->tenant, $connection);
        if ($conflict instanceof ConcurrencyConflict) {
            throw $conflict;
        }

        return new ZoneWriteResult(DnsAction::ZoneCreated, $created->zone->id, $created->zone, $created->nameServers, $already);
    }

    /**
     * {@inheritDoc}
     */
    public function delete(DnsCommandContext $context, ConnectionId $connection, ProviderZoneId $zone, ZoneDeletion $deletion, ?int $expectedVersion = null): ZoneWriteResult
    {
        $this->guard->authorize($context, DnsPermission::Delete, new DnsSubjectRef($connection, $zone));
        $snapshot = $this->snapshot;
        if ($expectedVersion !== null && !$snapshot instanceof DnsSnapshotStoreInterface) {
            throw new DnsValidationException('expected_version_unsupported');
        }
        $record = $this->access->loadActive($context, $connection);
        if ($expectedVersion !== null && $snapshot?->zoneVersion($context->tenant, $connection, $zone) !== $expectedVersion) {
            // A stale form (contract section 10): refused before any provider call.
            throw new StaleDnsRecordException();
        }
        $this->writes->assertNoTransaction();
        $provider = $this->providers->get($record->provider);
        $token    = $this->access->open($record);

        $ticket = $this->writes->begin($context, $record, DnsAction::ZoneDeleted, null, $zone, null, DnsWriteExecutor::requestHash(['zone_deleted', $connection->value, $zone->value, $deletion->typedName->value]));
        if ($ticket->replay instanceof WriteLogEntry) {
            return new ZoneWriteResult(DnsAction::ZoneDeleted, $zone, null, null, false, $ticket->replay->flag === WriteLogEntry::ALREADY_GONE, true, true);
        }

        $gone = false;

        try {
            $found = $provider->findZone($token, $zone) ?? throw new DnsNotFoundException();
            if (!$found->name->equals($deletion->typedName)) {
                throw new ZoneDeletionNotConfirmedException();
            }
            if ($this->settings->settings()->requireNoRecords && $this->holdsRecords($provider->listRecords($token, $zone))) {
                throw new DnsValidationException('zone_not_empty');
            }

            try {
                $provider->deleteZone($token, $zone);
            } catch (DnsNotFoundException) {
                $gone = true;
            }
        } catch (DnsKitException $e) {
            $e = DnsWriteExecutor::scoped($e, DnsScope::ZoneEdit);
            $this->writes->fail($ticket, $e);

            throw $e;
        }

        $count = null;
        // @igor-ignore - the executor calls the closure inside one unit and keeps nothing.
        $conflict = $this->writes->succeed($ticket, $zone, null, $gone ? WriteLogEntry::ALREADY_GONE : null, null, $snapshot instanceof DnsSnapshotStoreInterface ? function () use ($snapshot, $context, $connection, $zone, &$count): void {
            $count = $snapshot->tombstoneZone($context->tenant, $connection, $zone, $this->clock->now());
        } : null);
        $this->writes->publish(new DnsZoneDeleted($context->tenant, $context->actor, $connection, $this->clock->now(), $zone, $found->name, $count, $gone, !$conflict instanceof ConcurrencyConflict));
        $this->refresher?->followUp($context->tenant, $connection);
        if ($conflict instanceof ConcurrencyConflict) {
            throw $conflict;
        }

        return new ZoneWriteResult(DnsAction::ZoneDeleted, $zone, null, null, false, $gone);
    }

    /**
     * Whether a zone holds any record (ZFN-L3): the provider's total of every type, not only the managed ones.
     *
     * @param Page<DnsRecord> $page the first page, without a type filter
     */
    private function holdsRecords(Page $page): bool
    {
        return $page->items !== [] || ($page->total ?? 0) > 0;
    }

    /**
     * The account a zone is created in: the given one (when the last check listed accounts, it must be one of them),
     * else the only account the token sees (contract F2).
     *
     * @throws DnsValidationException `account_unknown` or `account_required`
     */
    private function account(ConnectionRecord $record, DnsProviderInterface $provider, #[SensitiveParameter] DnsApiToken $token, ?ProviderAccountId $account): ProviderAccountId
    {
        if ($account instanceof ProviderAccountId) {
            foreach ($record->accounts as $known) {
                if ($known->id->equals($account)) {
                    return $account;
                }
            }

            return $record->accounts === [] ? $account : throw new DnsValidationException('account_unknown');
        }
        $accounts = count($record->accounts) === 1 ? $record->accounts : $provider->listAccounts($token);

        return count($accounts) === 1 ? $accounts[0]->id : throw new DnsValidationException('account_required');
    }
}

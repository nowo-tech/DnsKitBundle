<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Application;

use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Dto\DnsRecord;
use Nowo\DnsKitBundle\Domain\Dto\Page;
use Nowo\DnsKitBundle\Domain\Dto\RecordInput;
use Nowo\DnsKitBundle\Domain\Dto\RecordPatch;
use Nowo\DnsKitBundle\Domain\Dto\RecordWriteResult;
use Nowo\DnsKitBundle\Domain\Enum\DnsAction;
use Nowo\DnsKitBundle\Domain\Enum\DnsPermission;
use Nowo\DnsKitBundle\Domain\Enum\DnsScope;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Event\DnsRecordCreated;
use Nowo\DnsKitBundle\Domain\Event\DnsRecordDeleted;
use Nowo\DnsKitBundle\Domain\Event\DnsRecordUpdated;
use Nowo\DnsKitBundle\Domain\Exception\DnsAlreadyExistsException;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;
use Nowo\DnsKitBundle\Domain\Exception\DnsProviderResponseException;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use Nowo\DnsKitBundle\Domain\Exception\StaleDnsRecordException;
use Nowo\DnsKitBundle\Domain\Model\WriteLogEntry;
use Nowo\DnsKitBundle\Domain\Port\DnsProviderInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsSnapshotStoreInterface;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\DnsApiToken;
use Nowo\DnsKitBundle\Domain\Value\DnsSubjectRef;
use Nowo\DnsKitBundle\Domain\Value\ProviderRecordId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\TransactionContract\ConcurrencyConflict;
use Psr\Clock\ClockInterface;
use SensitiveParameter;

/**
 * {@see DnsRecordServiceInterface}: guard, connection by `(tenant, id)`, input checked against the provider's
 * capabilities before any call, the zone (and record) looked up with the connection's token (a foreign id is "not
 * found"), provider call outside any unit, then the write-log unit and the event (contract sections 8, 11). Stateless.
 */
final readonly class DnsRecordService implements DnsRecordServiceInterface
{
    /**
     * Wires the collaborators.
     */
    public function __construct(
        private DnsKitGuard $guard,
        private ProviderRegistry $providers,
        private ConnectionAccess $access,
        private DnsWriteExecutor $writes,
        private ClockInterface $clock,
        private ?DnsSnapshotStoreInterface $snapshot = null,
        private ?DnsSnapshotRefresher $refresher = null,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function listLive(DnsCommandContext $context, ConnectionId $connection, ProviderZoneId $zone, ?string $cursor = null, ?RecordType $type = null): Page
    {
        $this->guard->authorize($context, DnsPermission::View, new DnsSubjectRef($connection, $zone));
        $record = $this->access->loadActive($context, $connection);
        $this->writes->assertNoTransaction();
        $page    = $this->providers->get($record->provider)->listRecords($this->access->open($record), $zone, $cursor, $type);
        $records = [];
        foreach ($page->items as $item) {
            // Record-level denies apply to the live list too (ZGB-L4), like the snapshot reader's.
            if ($this->guard->permits($context, DnsPermission::View, new DnsSubjectRef($connection, $zone, $item->id))) {
                $records[] = $item;
            }
        }

        return new Page($records, $page->nextCursor, $page->total);
    }

    /**
     * {@inheritDoc}
     */
    public function create(DnsCommandContext $context, ConnectionId $connection, ProviderZoneId $zone, RecordInput $input): RecordWriteResult
    {
        $this->guard->authorize($context, DnsPermission::Create, new DnsSubjectRef($connection, $zone));
        $record   = $this->access->loadActive($context, $connection);
        $provider = $this->providers->get($record->provider);
        RecordRules::input($input, $provider->capabilities(), null);
        $this->writes->assertNoTransaction();
        $token = $this->access->open($record);

        $ticket = $this->writes->begin($context, $record, DnsAction::RecordCreated, $input->type, $zone, null, DnsWriteExecutor::requestHash([
            'record_created', $connection->value, $zone->value, $input->type->value, $input->name->value, $input->content->value, $input->ttl->seconds, $input->proxied, $input->priority?->value, $input->comment,
        ]));
        if ($ticket->replay instanceof WriteLogEntry) {
            return new RecordWriteResult(DnsAction::RecordCreated, $zone, $ticket->replay->recordId ?? throw new DnsProviderResponseException(), null, $ticket->replay->flag === WriteLogEntry::ALREADY_EXISTED, false, true, true);
        }

        $already = false;

        try {
            $found = $provider->findZone($token, $zone) ?? throw new DnsNotFoundException();
            RecordRules::input($input, $provider->capabilities(), $found->name);

            try {
                $created = $provider->createRecord($token, $zone, $input);
            } catch (DnsAlreadyExistsException $e) {
                $created = $this->identical($provider, $token, $zone, $input) ?? throw $e;
                $already = true;
            }
        } catch (DnsKitException $e) {
            $e = DnsWriteExecutor::scoped($e, DnsScope::DnsEdit);
            $this->writes->fail($ticket, $e);

            throw $e;
        }

        $snapshot = $this->snapshot;
        // @igor-ignore - a DBAL store write inside the unit (one call per attempt), not a change of the service.
        $conflict = $this->writes->succeed($ticket, $zone, $created->id, $already ? WriteLogEntry::ALREADY_EXISTED : null, null, $snapshot instanceof DnsSnapshotStoreInterface ? fn () => $snapshot->writeRecord($context->tenant, $connection, $created, $this->clock->now()) : null);
        $this->writes->publish(new DnsRecordCreated($context->tenant, $context->actor, $connection, $this->clock->now(), $zone, $created->id, $created->type, $created->name, $created->values(), $already, !$conflict instanceof ConcurrencyConflict));
        $this->refresher?->followUp($context->tenant, $connection);
        if ($conflict instanceof ConcurrencyConflict) {
            throw $conflict;
        }

        return new RecordWriteResult(DnsAction::RecordCreated, $zone, $created->id, $created, $already);
    }

    /**
     * {@inheritDoc}
     */
    public function update(DnsCommandContext $context, ConnectionId $connection, ProviderZoneId $zone, ProviderRecordId $record, RecordPatch $patch, ?int $expectedVersion = null): RecordWriteResult
    {
        $this->guard->authorize($context, DnsPermission::Edit, new DnsSubjectRef($connection, $zone, $record));
        $this->versionSupported($expectedVersion);
        if ($patch->isEmpty()) {
            throw new DnsValidationException('patch_empty');
        }
        $stored = $this->access->loadActive($context, $connection);
        $this->assertVersion($context, $connection, $zone, $record, $expectedVersion);
        $provider = $this->providers->get($stored->provider);
        $this->writes->assertNoTransaction();
        $token = $this->access->open($stored);

        $ticket = $this->writes->begin($context, $stored, DnsAction::RecordUpdated, $patch->content?->type, $zone, $record, DnsWriteExecutor::requestHash([
            'record_updated', $connection->value, $zone->value, $record->value, $patch->content?->type->value, $patch->content?->value, $patch->ttl?->seconds, $patch->proxied, $patch->priority?->value, $patch->comment, $patch->clearComment,
        ]));
        if ($ticket->replay instanceof WriteLogEntry) {
            return new RecordWriteResult(DnsAction::RecordUpdated, $zone, $record, null, false, false, true, true);
        }

        try {
            $current = $provider->findRecord($token, $zone, $record) ?? throw new DnsNotFoundException();
            RecordRules::patch($patch, $current, $provider->capabilities());
            $updated = $provider->updateRecord($token, $zone, $record, $patch);
        } catch (DnsKitException $e) {
            $e = DnsWriteExecutor::scoped($e, DnsScope::DnsEdit);
            $this->writes->fail($ticket, $e);

            throw $e;
        }

        $snapshot = $this->snapshot;
        // @igor-ignore - a DBAL store write inside the unit (one call per attempt), not a change of the service.
        $conflict = $this->writes->succeed($ticket, $zone, $record, null, $current->type, $snapshot instanceof DnsSnapshotStoreInterface ? fn () => $snapshot->writeRecord($context->tenant, $connection, $updated, $this->clock->now()) : null);
        $this->refresher?->followUp($context->tenant, $connection);
        $this->writes->publish(new DnsRecordUpdated($context->tenant, $context->actor, $connection, $this->clock->now(), $zone, $record, $current->type, $current->name, $updated->values(), $current->values(), $this->changed($current, $updated), !$conflict instanceof ConcurrencyConflict));
        if ($conflict instanceof ConcurrencyConflict) {
            throw $conflict;
        }

        return new RecordWriteResult(DnsAction::RecordUpdated, $zone, $record, $updated);
    }

    /**
     * {@inheritDoc}
     */
    public function delete(DnsCommandContext $context, ConnectionId $connection, ProviderZoneId $zone, ProviderRecordId $record, ?int $expectedVersion = null): RecordWriteResult
    {
        $this->guard->authorize($context, DnsPermission::Delete, new DnsSubjectRef($connection, $zone, $record));
        $this->versionSupported($expectedVersion);
        $stored = $this->access->loadActive($context, $connection);
        $this->assertVersion($context, $connection, $zone, $record, $expectedVersion);
        $provider = $this->providers->get($stored->provider);
        $this->writes->assertNoTransaction();
        $token = $this->access->open($stored);

        $ticket = $this->writes->begin($context, $stored, DnsAction::RecordDeleted, null, $zone, $record, DnsWriteExecutor::requestHash(['record_deleted', $connection->value, $zone->value, $record->value]));
        if ($ticket->replay instanceof WriteLogEntry) {
            return new RecordWriteResult(DnsAction::RecordDeleted, $zone, $record, null, false, $ticket->replay->flag === WriteLogEntry::ALREADY_GONE, true, true);
        }

        $gone = false;

        try {
            $current = $provider->findRecord($token, $zone, $record) ?? throw new DnsNotFoundException();

            try {
                $provider->deleteRecord($token, $zone, $record);
            } catch (DnsNotFoundException) {
                $gone = true;
            }
        } catch (DnsKitException $e) {
            $e = DnsWriteExecutor::scoped($e, DnsScope::DnsEdit);
            $this->writes->fail($ticket, $e);

            throw $e;
        }

        $snapshot = $this->snapshot;
        // @igor-ignore - a DBAL store write inside the unit (one call per attempt), not a change of the service.
        $conflict = $this->writes->succeed($ticket, $zone, $record, $gone ? WriteLogEntry::ALREADY_GONE : null, $current->type, $snapshot instanceof DnsSnapshotStoreInterface ? fn () => $snapshot->removeRecord($context->tenant, $connection, $zone, $record, $this->clock->now()) : null);
        $this->refresher?->followUp($context->tenant, $connection);
        $this->writes->publish(new DnsRecordDeleted($context->tenant, $context->actor, $connection, $this->clock->now(), $zone, $record, $current->type, $current->name, $current->values(), $gone, !$conflict instanceof ConcurrencyConflict));
        if ($conflict instanceof ConcurrencyConflict) {
            throw $conflict;
        }

        return new RecordWriteResult(DnsAction::RecordDeleted, $zone, $record, null, false, $gone);
    }

    /**
     * Refuses a version check while the snapshot is off (no row to compare: refusing is safer than ignoring it).
     *
     * @throws DnsValidationException `expected_version_unsupported`
     */
    private function versionSupported(?int $expectedVersion): void
    {
        if ($expectedVersion !== null && !$this->snapshot instanceof DnsSnapshotStoreInterface) {
            throw new DnsValidationException('expected_version_unsupported');
        }
    }

    /**
     * A stale form is refused before any provider call (contract section 10): the record's snapshot row must still
     * have the version the form read.
     *
     * @throws StaleDnsRecordException
     */
    private function assertVersion(DnsCommandContext $context, ConnectionId $connection, ProviderZoneId $zone, ProviderRecordId $record, ?int $expectedVersion): void
    {
        if ($expectedVersion !== null && $this->snapshot?->recordVersion($context->tenant, $connection, $zone, $record) !== $expectedVersion) {
            throw new StaleDnsRecordException();
        }
    }

    /**
     * The existing record identical to the input (same type, name and content), for an idempotent create (contract
     * section 11.2), or null.
     *
     * @throws DnsKitException
     */
    private function identical(DnsProviderInterface $provider, #[SensitiveParameter] DnsApiToken $token, ProviderZoneId $zone, RecordInput $input): ?DnsRecord
    {
        foreach ($provider->findRecords($token, $zone, $input->type, $input->name) as $candidate) {
            if ($candidate->name->value === $input->name->value && $candidate->content->equals($input->content)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * The fields a change touched.
     *
     * @return list<string>
     */
    private function changed(DnsRecord $before, DnsRecord $after): array
    {
        $changed = [];
        if (!$before->content->equals($after->content)) {
            $changed[] = 'content';
        }
        if ($before->ttl->seconds !== $after->ttl->seconds) {
            $changed[] = 'ttl';
        }
        if ($before->proxied !== $after->proxied) {
            $changed[] = 'proxied';
        }
        if ($before->priority?->value !== $after->priority?->value) {
            $changed[] = 'priority';
        }
        if ($before->comment !== $after->comment) {
            $changed[] = 'comment';
        }

        return $changed;
    }
}

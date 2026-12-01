<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Unit\Domain;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Domain\Dto\ConnectionView;
use Nowo\DnsKitBundle\Domain\Dto\DnsAuditEntry;
use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Dto\DnsRecord;
use Nowo\DnsKitBundle\Domain\Dto\DnsRecordValues;
use Nowo\DnsKitBundle\Domain\Dto\ProviderAccount;
use Nowo\DnsKitBundle\Domain\Dto\ProviderCapabilities;
use Nowo\DnsKitBundle\Domain\Dto\RecordPatch;
use Nowo\DnsKitBundle\Domain\Dto\TokenCheck;
use Nowo\DnsKitBundle\Domain\Enum\DnsAction;
use Nowo\DnsKitBundle\Domain\Enum\DnsScope;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Enum\RefreshPhase;
use Nowo\DnsKitBundle\Domain\Enum\ScopeState;
use Nowo\DnsKitBundle\Domain\Enum\TokenStatus;
use Nowo\DnsKitBundle\Domain\Enum\WriteOutcome;
use Nowo\DnsKitBundle\Domain\Event\DnsConnectionAdded;
use Nowo\DnsKitBundle\Domain\Event\DnsConnectionChecked;
use Nowo\DnsKitBundle\Domain\Event\DnsConnectionRelabelled;
use Nowo\DnsKitBundle\Domain\Event\DnsConnectionRemoved;
use Nowo\DnsKitBundle\Domain\Event\DnsConnectionTokenReplaced;
use Nowo\DnsKitBundle\Domain\Event\DnsEvent;
use Nowo\DnsKitBundle\Domain\Event\DnsRecordCreated;
use Nowo\DnsKitBundle\Domain\Event\DnsRecordDeleted;
use Nowo\DnsKitBundle\Domain\Event\DnsRecordUpdated;
use Nowo\DnsKitBundle\Domain\Event\DnsSnapshotRefreshed;
use Nowo\DnsKitBundle\Domain\Event\DnsSnapshotRefreshFailed;
use Nowo\DnsKitBundle\Domain\Event\DnsZoneCreated;
use Nowo\DnsKitBundle\Domain\Event\DnsZoneDeleted;
use Nowo\DnsKitBundle\Domain\Exception\DnsAccessDeniedException;
use Nowo\DnsKitBundle\Domain\Exception\DnsAlreadyExistsException;
use Nowo\DnsKitBundle\Domain\Exception\DnsAuthenticationException;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Exception\DnsLimitExceededException;
use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;
use Nowo\DnsKitBundle\Domain\Exception\DnsProviderResponseException;
use Nowo\DnsKitBundle\Domain\Exception\DnsProviderUnavailableException;
use Nowo\DnsKitBundle\Domain\Exception\DnsRateLimitedException;
use Nowo\DnsKitBundle\Domain\Exception\DnsScopeMissingException;
use Nowo\DnsKitBundle\Domain\Exception\DnsSecretKeyUnavailableException;
use Nowo\DnsKitBundle\Domain\Exception\DnsSecretUnsealException;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use Nowo\DnsKitBundle\Domain\Exception\DnsWriteInProgressException;
use Nowo\DnsKitBundle\Domain\Exception\StaleDnsRecordException;
use Nowo\DnsKitBundle\Domain\Exception\ZoneDeletionNotConfirmedException;
use Nowo\DnsKitBundle\Domain\Model\ConnectionRecord;
use Nowo\DnsKitBundle\Domain\Model\WriteLogEntry;
use Nowo\DnsKitBundle\Domain\Settings\DnsKitSettings;
use Nowo\DnsKitBundle\Domain\Settings\SettingDefinition;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\ConnectionLabel;
use Nowo\DnsKitBundle\Domain\Value\Priority;
use Nowo\DnsKitBundle\Domain\Value\ProviderAccountId;
use Nowo\DnsKitBundle\Domain\Value\ProviderKey;
use Nowo\DnsKitBundle\Domain\Value\ProviderRecordId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\RecordContent;
use Nowo\DnsKitBundle\Domain\Value\RecordName;
use Nowo\DnsKitBundle\Domain\Value\SealedSecret;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\DnsKitBundle\Domain\Value\Ttl;
use Nowo\DnsKitBundle\Domain\Value\ZoneName;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Event\DnsKitEvents;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_filter;
use function array_map;
use function json_encode;

/**
 * DTOs, models, exceptions, events, enums and settings of the domain.
 */
final class ModelTest extends TestCase
{
    #[Test]
    public function exceptionsCarryCodesStatusesAndKeys(): void
    {
        $cases = [
            [new DnsValidationException('x'), 'DNS_001', 422, false], [new DnsNotFoundException(), 'DNS_002', 404, false], [new DnsAccessDeniedException(), 'DNS_003', 403, false],
            [new DnsAuthenticationException(), 'DNS_004', 422, false], [new DnsScopeMissingException(), 'DNS_005', 403, false], [new DnsRateLimitedException(3), 'DNS_006', 429, true],
            [new DnsAlreadyExistsException(), 'DNS_007', 409, false], [new DnsProviderUnavailableException(), 'DNS_008', 502, true], [new DnsProviderResponseException([1]), 'DNS_009', 502, false],
            [new StaleDnsRecordException(), 'DNS_010', 409, false], [new ZoneDeletionNotConfirmedException(), 'DNS_011', 422, false], [new DnsLimitExceededException(), 'DNS_012', 422, false],
            [new DnsSecretUnsealException(), 'DNS_013', 500, false], [new DnsSecretKeyUnavailableException('k1'), 'DNS_014', 500, true], [new DnsWriteInProgressException(), 'DNS_015', 409, false],
        ];
        foreach ($cases as [$e, $code, $status, $transient]) {
            self::assertSame([$code, $status, $transient], [$e->errorCode(), $e->httpStatus(), $e->isTransient()]);
        }
        self::assertSame('error.DNS_002', (new DnsNotFoundException())->translationKey());
        self::assertSame('error.DNS_003_plan', (new DnsAccessDeniedException(DnsAccessDeniedException::PLAN))->translationKey());
        self::assertSame('error.DNS_003', (new DnsAccessDeniedException())->translationKey());
        self::assertFalse((new DnsProviderUnavailableException(DnsProviderUnavailableException::OUTBOUND_DISABLED))->isTransient());
        self::assertSame(DnsScope::DnsEdit, (new DnsScopeMissingException(null, [9109]))->withScope(DnsScope::DnsEdit)->scope);
        foreach (['DNS_001', 'DNS_002', 'DNS_003', 'DNS_004', 'DNS_005', 'DNS_007', 'DNS_011', 'DNS_012', 'DNS_999'] as $code) {
            self::assertStringStartsWith('DNS_0', DnsKitException::fromCode($code)->errorCode());
        }
        self::assertSame('DNS_009', DnsKitException::fromCode('nope')->errorCode());
    }

    #[Test]
    public function dtosAndModels(): void
    {
        $now   = new DateTimeImmutable('2026-12-01 10:00:00');
        $check = TokenCheck::invalid($now);
        self::assertSame(TokenStatus::Invalid, $check->status);
        self::assertSame(ScopeState::Unknown, $check->scope(DnsScope::ZoneRead));
        self::assertSame(ScopeState::Unknown, (new TokenCheck(TokenStatus::Active, null, null, null, [], [], $now))->scope(DnsScope::DnsRead));

        $caps = new ProviderCapabilities(true, 60, [RecordType::A], 50, 100);
        self::assertTrue($caps->supports(RecordType::A));
        self::assertFalse($caps->supports(RecordType::MX));
        self::assertTrue((new RecordPatch())->isEmpty());
        self::assertFalse((new RecordPatch(clearComment: true))->isEmpty());
        self::assertTrue(RecordType::A->isProxiable() && RecordType::SRV->needsPriority() && RecordType::CAA->hasData() && !RecordType::TXT->hasData());

        $tenant = new TenantRef('acme');
        $ctx    = DnsCommandContext::system($tenant);
        self::assertTrue($ctx->system);
        self::assertFalse(DnsCommandContext::forActor($tenant, null)->system);

        $id      = new ConnectionId('01936f2a-0000-7000-8000-000000000001');
        $account = new ProviderAccount(new ProviderAccountId('a1'), 'Acme');
        $active  = new TokenCheck(TokenStatus::Active, 'tok', $now, $now, [DnsScope::DnsRead->value => ScopeState::Present], [$account], $now);
        $record  = ConnectionRecord::create($id, $tenant, new ProviderKey('cloudflare'), new ConnectionLabel('Main'), new SealedSecret('k1', 'abc'), 'wxyz', $active, new ActorRef('alice'), $now);
        self::assertTrue($record->isActive());
        self::assertSame(ScopeState::Present, $record->scope(DnsScope::DnsRead));
        self::assertSame(ScopeState::Unknown, $record->scope(DnsScope::ZoneEdit));
        $resealed = $record->withSealed(new SealedSecret('k2', 'def'), $now);
        self::assertSame(['k2', 2, 'wxyz'], [$resealed->sealedToken->keyId, $resealed->version, $resealed->tokenLast4]);
        $view = ConnectionView::of($record->withLabel(new ConnectionLabel('Other'), null, $now));
        self::assertSame(['Other', 2], [$view->label, $view->version]);

        $entry = new WriteLogEntry('e1', $tenant, $id, DnsAction::RecordCreated, null, null, null, null, null, WriteOutcome::Pending, null, null, null, $now);
        $done  = $entry->finished(WriteOutcome::Done, new ProviderZoneId('z'), new ProviderRecordId('r'), null, WriteLogEntry::ALREADY_EXISTED, $now, RecordType::A);
        self::assertSame(['z', 'r', RecordType::A, WriteOutcome::Done], [$done->zoneId?->value, $done->recordId?->value, $done->recordType, $done->outcome]);
    }

    #[Test]
    public function eventsCarryIdsAndHashedTxtOnly(): void
    {
        $now    = new DateTimeImmutable('2026-12-01 10:00:00');
        $tenant = new TenantRef('acme');
        $actor  = new ActorRef('alice');
        $id     = new ConnectionId('01936f2a-0000-7000-8000-000000000001');
        $key    = new ProviderKey('cloudflare');
        $zone   = new ProviderZoneId('z1');
        $rid    = new ProviderRecordId('r1');
        $name   = new RecordName('www.example.com');
        $txt    = DnsRecordValues::of(RecordContent::of(RecordType::TXT, 'secret-verification'), new Ttl(1), null, null);
        $mx     = (new DnsRecord($rid, $zone, RecordType::MX, $name, RecordContent::of(RecordType::MX, 'mx.example.com'), new Ttl(300), null, false, new Priority(10)))->values();
        $events = [
            new DnsConnectionAdded($tenant, $actor, $id, $now, $key, 'wxyz'),
            new DnsConnectionTokenReplaced($tenant, $actor, $id, $now, $key, 'wxyz', 'abcd'),
            new DnsConnectionRelabelled($tenant, $actor, $id, $now, $key),
            new DnsConnectionRemoved($tenant, null, $id, $now, $key),
            new DnsConnectionChecked($tenant, $actor, $id, $now, $key, TokenStatus::Active, [DnsScope::DnsRead->value => ScopeState::Present]),
            new DnsZoneCreated($tenant, $actor, $id, $now, $zone, new ZoneName('example.com'), ['ns1.example.net'], false, true),
            new DnsZoneDeleted($tenant, $actor, $id, $now, $zone, new ZoneName('example.com'), null, true, false),
            new DnsRecordCreated($tenant, $actor, $id, $now, $zone, $rid, RecordType::TXT, $name, $txt, false, true),
            new DnsRecordUpdated($tenant, $actor, $id, $now, $zone, $rid, RecordType::MX, $name, $mx, $mx, ['ttl'], true),
            new DnsRecordDeleted($tenant, $actor, $id, $now, $zone, $rid, RecordType::TXT, $name, $txt, false, true),
            new DnsSnapshotRefreshed($tenant, null, $id, $now, 3, 40, 2, 1, 0, 1200),
            new DnsSnapshotRefreshFailed($tenant, null, $id, $now, 'DNS_006', RefreshPhase::Records, true),
        ];
        self::assertSame(DnsKitEvents::all(), array_map(static fn (DnsEvent $e): string => $e::class, $events));
        foreach ($events as $event) {
            $entry = DnsAuditEntry::of($event);
            self::assertSame($event->action()->value, $entry->fields['action']);
            self::assertSame([$tenant, $id, $now], [$event->tenant(), $event->connection(), $event->occurredAt()]);
            self::assertStringStartsWith('dns.', $entry->key);
            self::assertStringNotContainsString('secret-verification', (string) json_encode($entry->toArray()));
        }
        self::assertNull($events[3]->actor());
        self::assertSame(['content' => 'mx.example.com', 'content_fingerprint' => null, 'ttl' => 300, 'proxied' => null, 'priority' => 10], $mx->toArray());
        self::assertSame(['zone_read' => 'unknown', 'dns_read' => 'present'], ['zone_read' => 'unknown'] + $events[4]->auditFields()['scopes']);
        self::assertSame(['action' => 'snapshot_refreshed', 'zone_count' => 3, 'record_count' => 40, 'added' => 2, 'changed' => 1, 'removed' => 0, 'duration_ms' => 1200], $events[10]->auditFields());
        self::assertSame(['dns.snapshot.refresh_failed', ['action' => 'snapshot_refresh_failed', 'error_code' => 'DNS_006', 'phase' => 'records', 'transient' => true]], [$events[11]->auditKey(), $events[11]->auditFields()]);
    }

    #[Test]
    public function settingsAreClampedAndFailClosed(): void
    {
        $defaults = DnsKitSettings::defaults();
        self::assertTrue($defaults->outboundEnabled);
        $settings = DnsKitSettings::fromArray([
            'outbound.enabled' => 'false', 'outbound.timeout' => '500', 'outbound.max_duration' => -5, 'outbound.max_response_bytes' => 'abc',
            'outbound.retries' => '3', 'limits.max_connections_per_tenant' => 1000, 'zone_delete.require_no_records' => 1, 'audit.fail_mode' => 'strict', 'unknown' => 1,
        ]);
        self::assertSame([false, 60, 1, 8388608, 3, 100, true, 'strict'], [$settings->outboundEnabled, $settings->timeout, $settings->maxDuration, $settings->maxResponseBytes, $settings->retries, $settings->maxConnectionsPerTenant, $settings->requireNoRecords, $settings->auditFailMode]);
        $invalid = DnsKitSettings::fromArray(['outbound.enabled' => 'maybe', 'audit.fail_mode' => 'loud', 'zone_delete.require_no_records' => 'x']);
        self::assertFalse($invalid->outboundEnabled, 'fail closed');
        self::assertSame(DnsKitSettings::AUDIT_STRICT, $invalid->auditFailMode, 'fail closed');
        self::assertTrue($invalid->requireNoRecords, 'a deletion guard fails closed (ZFN-L3)');
        self::assertFalse(DnsKitSettings::fromArray([])->requireNoRecords);
        self::assertTrue(DnsKitSettings::fromArray(['outbound.enabled' => true, 'zone_delete.require_no_records' => '0'])->outboundEnabled);
        self::assertCount(16, $defaults->toArray());
        $paced = DnsKitSettings::fromArray(['outbound.max_requests_per_second' => 99, 'limits.max_zones_per_connection' => '5', 'limits.max_records_per_zone' => 0, 'snapshot.tombstone_days' => 400, 'snapshot.stale_after_hours' => 'x', 'refresh.debounce_seconds' => '0', 'refresh.lease_seconds' => 10]);
        self::assertSame([20, 5, 1, 365, 24, 0, 60], [$paced->maxRequestsPerSecond, $paced->maxZonesPerConnection, $paced->maxRecordsPerZone, $paced->tombstoneDays, $paced->staleAfterHours, $paced->debounceSeconds, $paced->leaseSeconds]);
        foreach (DnsKitSettings::runtimeDefinitions() as $definition) {
            self::assertTrue($definition->isRuntime());
            self::assertArrayHasKey($definition->key, $defaults->toArray());
        }
        $envOnly = array_filter(DnsKitSettings::definitions(), static fn (SettingDefinition $d): bool => !$d->isRuntime());
        self::assertContains('outbound.enabled', array_map(static fn (SettingDefinition $d): string => $d->key, $envOnly));
        self::assertContains('secrets.keys', array_map(static fn (SettingDefinition $d): string => $d->key, array_filter($envOnly, static fn (SettingDefinition $d): bool => $d->secret)));
    }
}

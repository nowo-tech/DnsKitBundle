<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Integration\Database;

use LogicException;
use Nowo\DnsKitBundle\Domain\Dto\RecordInput;
use Nowo\DnsKitBundle\Domain\Dto\RecordPatch;
use Nowo\DnsKitBundle\Domain\Dto\RecordWriteResult;
use Nowo\DnsKitBundle\Domain\Dto\ZoneDeletion;
use Nowo\DnsKitBundle\Domain\Dto\ZoneWriteResult;
use Nowo\DnsKitBundle\Domain\Enum\ConnectionStatus;
use Nowo\DnsKitBundle\Domain\Enum\DnsScope;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Enum\ScopeState;
use Nowo\DnsKitBundle\Domain\Enum\SslMode;
use Nowo\DnsKitBundle\Domain\Event\DnsRecordCreated;
use Nowo\DnsKitBundle\Domain\Event\DnsRecordDeleted;
use Nowo\DnsKitBundle\Domain\Event\DnsRecordUpdated;
use Nowo\DnsKitBundle\Domain\Event\DnsZoneCreated;
use Nowo\DnsKitBundle\Domain\Event\DnsZoneDeleted;
use Nowo\DnsKitBundle\Domain\Exception\DnsAlreadyExistsException;
use Nowo\DnsKitBundle\Domain\Exception\DnsAuthenticationException;
use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;
use Nowo\DnsKitBundle\Domain\Exception\DnsProviderUnavailableException;
use Nowo\DnsKitBundle\Domain\Exception\DnsRateLimitedException;
use Nowo\DnsKitBundle\Domain\Exception\DnsScopeMissingException;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use Nowo\DnsKitBundle\Domain\Exception\ZoneDeletionNotConfirmedException;
use Nowo\DnsKitBundle\Domain\Settings\DnsKitSettings;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\Priority;
use Nowo\DnsKitBundle\Domain\Value\ProviderAccountId;
use Nowo\DnsKitBundle\Domain\Value\ProviderRecordId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\RecordContent;
use Nowo\DnsKitBundle\Domain\Value\RecordName;
use Nowo\DnsKitBundle\Domain\Value\Ttl;
use Nowo\DnsKitBundle\Domain\Value\ZoneName;
use Nowo\DnsKitBundle\Infrastructure\Dbal\TableNames;
use Nowo\DnsKitBundle\Testing\FakeCloudflareApi;
use Nowo\DnsKitBundle\Tests\Support\Harness;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

use function bin2hex;
use function count;
use function hash;
use function json_encode;
use function random_bytes;

/**
 * Zones and records end to end (contract sections 8, 11, 13): the provider call outside any unit, the write log, the
 * idempotent mappings, the typed-name delete, events with TXT hashed, and failure bookkeeping.
 */
final class ZoneRecordServiceTest extends TestCase
{
    private Harness $h;

    private ConnectionId $conn;

    protected function setUp(): void
    {
        $this->h    = Harness::fresh();
        $this->conn = new ConnectionId($this->h->connect());
    }

    protected function tearDown(): void
    {
        $this->h->connection->close();
    }

    #[Test]
    public function zonesAreCreatedListedDetailedAndDeleted(): void
    {
        $created = $this->h->zones->create(Harness::ctx(), $this->conn, new ZoneName('Exämple.COM.'));
        self::assertSame('xn--exmple-cua.com', $created->zone?->name->value);
        self::assertSame(['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'], $created->nameServers);
        self::assertFalse($created->alreadyExisted);
        $event = $this->h->events->events[1];
        self::assertInstanceOf(DnsZoneCreated::class, $event);
        self::assertTrue($event->snapshotSynced);

        self::assertCount(1, $this->h->zones->listLive(Harness::ctx(), $this->conn)->items);
        $details = $this->h->zones->details(Harness::ctx(), $this->conn, $created->zoneId);
        self::assertSame(SslMode::Full, $details->sslMode);
        self::assertSame('2027-01-02', $details->registrarExpiresOn?->format('Y-m-d'));

        try {
            $this->h->zones->delete(Harness::ctx(), $this->conn, $created->zoneId, new ZoneDeletion(new ZoneName('example.com')));
            self::fail('typed name');
        } catch (ZoneDeletionNotConfirmedException) {
        }
        self::assertCount(1, $this->h->api->zones(), 'no delete call after a mismatch');

        $deleted = $this->h->zones->delete(Harness::ctx(), $this->conn, $created->zoneId, new ZoneDeletion(new ZoneName('exämple.com')));
        self::assertFalse($deleted->alreadyGone);
        self::assertSame([], $this->h->api->zones());
        self::assertInstanceOf(DnsZoneDeleted::class, $this->h->events->events[2]);
        $rows = $this->h->connection->fetchAllAssociative('SELECT action, outcome, error_code FROM ' . (new TableNames())->writeLog() . ' ORDER BY occurred_at, action');
        self::assertCount(3, $rows);

        try {
            $this->h->zones->details(Harness::ctx(), $this->conn, $created->zoneId);
            self::fail('gone');
        } catch (DnsNotFoundException) {
        }
    }

    #[Test]
    public function zoneCreateIsIdempotentAndPicksTheAccount(): void
    {
        $name = new ZoneName('example.com');
        $this->h->zones->create(Harness::ctx(), $this->conn, $name);
        $again = $this->h->zones->create(Harness::ctx(), $this->conn, $name, new ProviderAccountId(Harness::ACC1));
        self::assertTrue($again->alreadyExisted);

        // Another account holds the same name: not ours.
        $other = new ConnectionId($this->h->connect('acme', 'Other', $this->h->token(null, [Harness::ACC2])));
        try {
            $this->h->zones->create(Harness::ctx(), $other, $name);
            self::fail('exists elsewhere');
        } catch (DnsAlreadyExistsException) {
        }
        // The token sees two accounts: the caller must pick one known to the connection.
        $both = new ConnectionId($this->h->connect('acme', 'Both', $this->h->token(null, [Harness::ACC1, Harness::ACC2])));
        foreach ([null, 'ffffffffffffffffffffffffffffffff'] as $account) {
            try {
                $this->h->zones->create(Harness::ctx(), $both, new ZoneName('two.example'), $account !== null ? new ProviderAccountId($account) : null);
                self::fail('account');
            } catch (DnsValidationException $e) {
                self::assertContains($e->reason, ['account_required', 'account_unknown']);
            }
        }
        self::assertSame(Harness::ACC2, $this->h->zones->create(Harness::ctx(), $both, new ZoneName('two.example'), new ProviderAccountId(Harness::ACC2))->zone?->accountId->value);

        // A connection whose last check listed no account (account scope missing): the live list decides.
        $blind = new ConnectionId($this->h->connect('acme', 'Blind', $this->h->token(null, [Harness::ACC1], ['zone_read', 'zone_edit'])));
        try {
            $this->h->zones->create(Harness::ctx(), $blind, new ZoneName('blind.example'));
            self::fail('no account visible');
        } catch (DnsScopeMissingException) {
        }
        self::assertSame(Harness::ACC1, $this->h->zones->create(Harness::ctx(), $blind, new ZoneName('blind.example'), new ProviderAccountId(Harness::ACC1))->zone?->accountId->value);
    }

    #[Test]
    public function recordsAreCreatedUpdatedAndDeletedWithTxtHashed(): void
    {
        $zone  = $this->h->zones->create(Harness::ctx(), $this->conn, new ZoneName('example.com'))->zoneId;
        $name  = new ZoneName('example.com');
        $input = new RecordInput(RecordName::inZone('_dmarc', $name), RecordContent::of(RecordType::TXT, 'v=DMARC1; p=reject'), new Ttl(300), null, null, 'policy');
        $made  = $this->h->records->create(Harness::ctx(), $this->conn, $zone, $input);
        self::assertSame('_dmarc.example.com', $made->record?->name->value);
        $event = $this->h->events->events[2];
        self::assertInstanceOf(DnsRecordCreated::class, $event);
        self::assertNull($event->values->content);
        self::assertSame('sha256:' . hash('sha256', 'v=DMARC1; p=reject'), $event->values->contentFingerprint);

        // An identical record already there is returned as created.
        $again = $this->h->records->create(Harness::ctx(), $this->conn, $zone, $input);
        self::assertTrue($again->alreadyExisted);
        self::assertSame($made->recordId->value, $again->recordId->value);

        $updated = $this->h->records->update(Harness::ctx(), $this->conn, $zone, $made->recordId, new RecordPatch(RecordContent::of(RecordType::TXT, 'v=DMARC1; p=none'), new Ttl(600), null, null, null, true));
        self::assertSame(600, $updated->record?->ttl->seconds);
        $change = $this->h->events->events[4];
        self::assertInstanceOf(DnsRecordUpdated::class, $change);
        self::assertSame(['content', 'ttl', 'comment'], $change->changedFields);
        self::assertNull($change->previous->content);

        $mx = $this->h->records->create(Harness::ctx(), $this->conn, $zone, new RecordInput(RecordName::inZone('@', $name), RecordContent::of(RecordType::MX, 'mail.example.com'), new Ttl(1), null, new Priority(10)));
        $this->h->records->update(Harness::ctx(), $this->conn, $zone, $mx->recordId, new RecordPatch(priority: new Priority(20)));
        $a = $this->h->records->create(Harness::ctx(), $this->conn, $zone, new RecordInput(RecordName::inZone('www', $name), RecordContent::of(RecordType::A, '192.0.2.1'), new Ttl(1), true));
        $this->h->records->update(Harness::ctx(), $this->conn, $zone, $a->recordId, new RecordPatch(proxied: false));
        self::assertCount(3, $this->h->records->listLive(Harness::ctx(), $this->conn, $zone)->items);
        self::assertCount(1, $this->h->records->listLive(Harness::ctx(), $this->conn, $zone, null, RecordType::MX)->items);

        $deleted = $this->h->records->delete(Harness::ctx(), $this->conn, $zone, $made->recordId);
        self::assertFalse($deleted->alreadyGone);
        $event = $this->h->events->events[count($this->h->events->events) - 1];
        self::assertInstanceOf(DnsRecordDeleted::class, $event);
        self::assertSame(RecordType::TXT, $event->recordType);

        try {
            $this->h->records->delete(Harness::ctx(), $this->conn, $zone, $made->recordId);
            self::fail('gone');
        } catch (DnsNotFoundException) {
        }
    }

    #[Test]
    public function inputIsCheckedBeforeAnyProviderCall(): void
    {
        $zone  = $this->h->zones->create(Harness::ctx(), $this->conn, new ZoneName('example.com'))->zoneId;
        $calls = count($this->h->api->requests);
        $name  = new ZoneName('example.com');
        foreach ([
            new RecordInput(RecordName::inZone('www', $name), RecordContent::of(RecordType::A, '192.0.2.1'), new Ttl(1)),
            new RecordInput(RecordName::inZone('www', $name), RecordContent::of(RecordType::TXT, 'x'), new Ttl(1), false),
            new RecordInput(RecordName::inZone('@', $name), RecordContent::of(RecordType::MX, 'mx.example.com'), new Ttl(1)),
            new RecordInput(RecordName::inZone('www', $name), RecordContent::of(RecordType::TXT, 'x'), new Ttl(1), null, new Priority(1)),
            new RecordInput(RecordName::inZone('www', $name), RecordContent::of(RecordType::TXT, 'x'), new Ttl(45)),
            new RecordInput(RecordName::inZone('sip', $name), RecordContent::of(RecordType::SRV, '1 5060 sip.example.com'), new Ttl(1), null, new Priority(1)),
        ] as $input) {
            try {
                $this->h->records->create(Harness::ctx(), $this->conn, $zone, $input);
                self::fail('invalid input');
            } catch (DnsValidationException) {
            }
        }
        self::assertCount($calls, $this->h->api->requests, 'refused before any provider call');
    }

    #[Test]
    public function recordsOutsideTheZoneAndForeignIdsAreRefused(): void
    {
        $zone = $this->h->zones->create(Harness::ctx(), $this->conn, new ZoneName('example.com'))->zoneId;
        try {
            $this->h->records->create(Harness::ctx(), $this->conn, $zone, new RecordInput(new RecordName('www.other.org'), RecordContent::of(RecordType::TXT, 'x'), new Ttl(1)));
            self::fail('outside');
        } catch (DnsValidationException $e) {
            self::assertSame('record_name_outside_zone', $e->reason);
        }
        $foreign = new ProviderZoneId('0123456789abcdef0123456789abcdef');
        foreach ([
            fn (): RecordWriteResult => $this->h->records->create(Harness::ctx(), $this->conn, $foreign, new RecordInput(new RecordName('www.example.com'), RecordContent::of(RecordType::TXT, 'x'), new Ttl(1))),
            fn (): RecordWriteResult => $this->h->records->update(Harness::ctx(), $this->conn, $zone, new ProviderRecordId('0123456789abcdef0123456789abcdef'), new RecordPatch(ttl: new Ttl(60))),
            fn (): ZoneWriteResult => $this->h->zones->delete(Harness::ctx(), $this->conn, $foreign, new ZoneDeletion(new ZoneName('example.com'))),
        ] as $call) {
            try {
                $call();
                self::fail('foreign');
            } catch (DnsNotFoundException) {
            }
        }
        foreach ([
            fn (): RecordWriteResult => $this->h->records->update(Harness::ctx(), $this->conn, $zone, new ProviderRecordId('0123456789abcdef0123456789abcdef'), new RecordPatch()),
            fn (): RecordWriteResult => $this->h->records->update(Harness::ctx(), $this->conn, $zone, new ProviderRecordId('0123456789abcdef0123456789abcdef'), new RecordPatch(ttl: new Ttl(60)), 3),
            fn (): RecordWriteResult => $this->h->records->delete(Harness::ctx(), $this->conn, $zone, new ProviderRecordId('0123456789abcdef0123456789abcdef'), 3),
            fn (): ZoneWriteResult => $this->h->zones->delete(Harness::ctx(), $this->conn, $zone, new ZoneDeletion(new ZoneName('example.com')), 3),
        ] as $call) {
            try {
                $call();
                self::fail('refused');
            } catch (DnsValidationException $e) {
                self::assertContains($e->reason, ['patch_empty', 'expected_version_unsupported']);
            }
        }
    }

    #[Test]
    public function idempotencyKeysReplayTheStoredOutcome(): void
    {
        $ctx   = Harness::ctx('acme', 'alice', 'dialog-0001');
        $first = $this->h->zones->create($ctx, $this->conn, new ZoneName('example.com'));
        $calls = count($this->h->api->requests);
        $again = $this->h->zones->create($ctx, $this->conn, new ZoneName('example.com'));
        self::assertTrue($again->replayed);
        self::assertSame($first->zoneId->value, $again->zoneId->value);
        self::assertCount($calls, $this->h->api->requests, 'the replay calls nothing');

        try {
            $this->h->zones->create($ctx, $this->conn, new ZoneName('other.example'));
            self::fail('reused');
        } catch (DnsValidationException $e) {
            self::assertSame('idempotency_key_reused', $e->reason);
        }

        // A failed call is stored and replayed as the same failure without a provider call.
        $failing = Harness::ctx('acme', 'alice', 'dialog-0002');
        try {
            $this->h->zones->delete($failing, $this->conn, $first->zoneId, new ZoneDeletion(new ZoneName('example.org')));
            self::fail('typed');
        } catch (ZoneDeletionNotConfirmedException) {
        }
        try {
            $this->h->zones->delete($failing, $this->conn, $first->zoneId, new ZoneDeletion(new ZoneName('example.org')));
            self::fail('replayed failure');
        } catch (ZoneDeletionNotConfirmedException) {
        }

        // Record create / update / delete replays.
        $zone = $first->zoneId;
        $in   = new RecordInput(new RecordName('www.example.com'), RecordContent::of(RecordType::CNAME, 'example.com'), new Ttl(1), false);
        $k3   = Harness::ctx('acme', 'alice', 'dialog-0003');
        $rec  = $this->h->records->create($k3, $this->conn, $zone, $in);
        self::assertTrue($this->h->records->create($k3, $this->conn, $zone, $in)->replayed);
        $k4 = Harness::ctx('acme', 'alice', 'dialog-0004');
        $this->h->records->update($k4, $this->conn, $zone, $rec->recordId, new RecordPatch(ttl: new Ttl(120)));
        self::assertTrue($this->h->records->update($k4, $this->conn, $zone, $rec->recordId, new RecordPatch(ttl: new Ttl(120)))->replayed);
        $k5 = Harness::ctx('acme', 'alice', 'dialog-0005');
        $this->h->records->delete($k5, $this->conn, $zone, $rec->recordId);
        self::assertTrue($this->h->records->delete($k5, $this->conn, $zone, $rec->recordId)->replayed);
        $k6 = Harness::ctx('acme', 'alice', 'dialog-0006');
        $this->h->zones->delete($k6, $this->conn, $zone, new ZoneDeletion(new ZoneName('example.com')));
        self::assertTrue($this->h->zones->delete($k6, $this->conn, $zone, new ZoneDeletion(new ZoneName('example.com')))->replayed);
    }

    #[Test]
    public function transientFailuresFreeTheKeyAndAreLogged(): void
    {
        $ctx = Harness::ctx('acme', 'alice', 'dialog-0100');
        $this->h->api->queue(new MockResponse('{}', ['http_code' => 503]));
        try {
            $this->h->zones->create(Harness::ctx(), $this->conn, new ZoneName('example.com'));
        } catch (DnsProviderUnavailableException) {
        }
        // Queue: GET accounts is skipped (the connection has one account), so the 429 hits the create.
        $this->h->api->queue(new MockResponse('{}', ['http_code' => 429, 'response_headers' => ['retry-after: 30']]));
        try {
            $this->h->zones->create($ctx, $this->conn, new ZoneName('example.com'));
            self::fail('rate limited');
        } catch (DnsRateLimitedException $e) {
            self::assertSame(30, $e->retryAfterSeconds);
        }
        self::assertFalse($this->h->zones->create($ctx, $this->conn, new ZoneName('example.com'))->replayed, 'the key was freed');
        $rows = $this->h->connection->fetchFirstColumn('SELECT error_code FROM ' . (new TableNames())->writeLog() . ' WHERE error_code IS NOT NULL ORDER BY error_code');
        self::assertSame(['DNS_008'], $rows);
    }

    #[Test]
    public function writeScopeAndTokenFailuresUpdateTheConnection(): void
    {
        $value = 'test_' . bin2hex(random_bytes(20));
        $conn  = new ConnectionId($this->h->connect('acme', 'ReadOnly', $this->h->token($value, [Harness::ACC1], ['zone_read', 'dns_read', 'account_read'])));
        try {
            $this->h->zones->create(Harness::ctx(), $conn, new ZoneName('example.com'));
            self::fail('scope');
        } catch (DnsScopeMissingException $e) {
            self::assertSame(DnsScope::ZoneEdit, $e->scope);
        }
        $zone = $this->h->api->addZone(Harness::ACC1, 'example.com');
        try {
            $this->h->records->create(Harness::ctx(), $conn, new ProviderZoneId($zone), new RecordInput(new RecordName('a.example.com'), RecordContent::of(RecordType::TXT, 'x'), new Ttl(1)));
            self::fail('scope');
        } catch (DnsScopeMissingException $e) {
            self::assertSame(DnsScope::DnsEdit, $e->scope);
        }
        $view = null;
        foreach ($this->h->connections->list(Harness::ctx()) as $candidate) {
            $view = $candidate->id->equals($conn) ? $candidate : $view;
        }
        self::assertSame(ScopeState::Missing, $view?->scopes[DnsScope::ZoneEdit->value]);
        self::assertSame(ScopeState::Missing, $view->scopes[DnsScope::DnsEdit->value]);

        // Revoked at Cloudflare: the next write marks the connection invalid.
        $this->h->api->queue(FakeCloudflareApi::error(401, 10000));
        try {
            $this->h->zones->create(Harness::ctx(), $this->conn, new ZoneName('another.example'));
            self::fail('revoked');
        } catch (DnsAuthenticationException) {
        }
        self::assertSame(ConnectionStatus::Invalid, $this->h->access->load(Harness::ctx(), $this->conn)->status);
    }

    #[Test]
    public function requireNoRecordsAndAlreadyGoneZones(): void
    {
        $zone = $this->h->zones->create(Harness::ctx(), $this->conn, new ZoneName('example.com'))->zoneId;
        $this->h->records->create(Harness::ctx(), $this->conn, $zone, new RecordInput(new RecordName('example.com'), RecordContent::of(RecordType::TXT, 'x'), new Ttl(1)));
        $this->h->settings->settings = new DnsKitSettings(requireNoRecords: true);
        try {
            $this->h->zones->delete(Harness::ctx(), $this->conn, $zone, new ZoneDeletion(new ZoneName('example.com')));
            self::fail('not empty');
        } catch (DnsValidationException $e) {
            self::assertSame('zone_not_empty', $e->reason);
        }
        $this->h->settings->settings = new DnsKitSettings();
        // Deleted at Cloudflare between the lookup and the delete call.
        $found = $this->h->api->zones()[$zone->value];
        $this->h->api->queue(new MockResponse((string) json_encode(['success' => true, 'errors' => [], 'result' => $found]), ['http_code' => 200]), FakeCloudflareApi::error(404, 7003));
        self::assertTrue($this->h->zones->delete(Harness::ctx(), $this->conn, $zone, new ZoneDeletion(new ZoneName('example.com')))->alreadyGone);

        $zone2  = $this->h->zones->create(Harness::ctx(), $this->conn, new ZoneName('example.net'))->zoneId;
        $record = $this->h->records->create(Harness::ctx(), $this->conn, $zone2, new RecordInput(new RecordName('example.net'), RecordContent::of(RecordType::TXT, 'x'), new Ttl(1)))->record;
        self::assertNotNull($record);
        $raw = $this->h->api->records($zone2->value)[$record->id->value];
        $this->h->api->queue(new MockResponse((string) json_encode(['success' => true, 'errors' => [], 'result' => $raw]), ['http_code' => 200]), FakeCloudflareApi::error(404, 81044));
        self::assertTrue($this->h->records->delete(Harness::ctx(), $this->conn, $zone2, $record->id)->alreadyGone);
    }

    #[Test]
    public function aProviderCallInsideAnOpenTransactionIsRefused(): void
    {
        $this->h->connection->beginTransaction();
        try {
            $this->h->zones->listLive(Harness::ctx(), $this->conn);
            self::fail('rule 9');
        } catch (LogicException $e) {
            self::assertStringContainsString('rule 9', $e->getMessage());
        } finally {
            $this->h->connection->rollBack();
        }
    }

    #[Test]
    public function auditFailuresAreLoggedOrStrict(): void
    {
        $this->h->audit->fail = true;
        $this->h->zones->create(Harness::ctx(), $this->conn, new ZoneName('example.com'));
        self::assertSame('DNS kit audit entry failed after a write.', $this->h->logger->records[count($this->h->logger->records) - 1]['message']);
        $this->h->settings->settings = new DnsKitSettings(auditFailMode: DnsKitSettings::AUDIT_STRICT);
        $this->expectExceptionMessage('audit store down');
        $this->h->zones->create(Harness::ctx(), $this->conn, new ZoneName('example.org'));
    }
}

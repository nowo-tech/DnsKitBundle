<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Integration\Database;

use LogicException;
use Nowo\DnsKitBundle\Application\DnsSnapshotReader;
use Nowo\DnsKitBundle\Bridge\DoctrineEncrypt\DoctrineEncryptDnsSecretBox;
use Nowo\DnsKitBundle\Bridge\Scheduler\RefreshAllDnsConnections;
use Nowo\DnsKitBundle\Bridge\Scheduler\RefreshAllDnsConnectionsHandler;
use Nowo\DnsKitBundle\Domain\Dto\Page;
use Nowo\DnsKitBundle\Domain\Dto\PageRequest;
use Nowo\DnsKitBundle\Domain\Dto\RecordFilter;
use Nowo\DnsKitBundle\Domain\Dto\RecordSnapshotView;
use Nowo\DnsKitBundle\Domain\Dto\RecordWriteResult;
use Nowo\DnsKitBundle\Domain\Dto\ZoneDeletion;
use Nowo\DnsKitBundle\Domain\Dto\ZoneFilter;
use Nowo\DnsKitBundle\Domain\Dto\ZoneWriteResult;
use Nowo\DnsKitBundle\Domain\Enum\ConnectionStatus;
use Nowo\DnsKitBundle\Domain\Enum\DnsPermission;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Enum\RefreshOutcome;
use Nowo\DnsKitBundle\Domain\Enum\RefreshStatus;
use Nowo\DnsKitBundle\Domain\Exception\DnsAccessDeniedException;
use Nowo\DnsKitBundle\Domain\Exception\DnsAuthenticationException;
use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\DnsSubjectRef;
use Nowo\DnsKitBundle\Domain\Value\ProviderRecordId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\SealedSecret;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\DnsKitBundle\Domain\Value\ZoneName;
use Nowo\DnsKitBundle\Infrastructure\Secret\SodiumDnsSecretBox;
use Nowo\DnsKitBundle\Tests\Support\Harness;
use Nowo\DoctrineEncryptBundle\Encryptors\EncryptorRegistryInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_map;
use function array_slice;
use function count;
use function explode;
use function random_bytes;
use function sprintf;

/**
 * The fixes of the 0.2.1 delta audit ZGE: narrowed lists read only as far as the page needs, with a lower-bound total
 * and a truncated flag past the scan cap (M1, L1), object-level denies answered as "not found" everywhere (L2), the
 * scheduled tick that purges even when its requests fail (L3), a run whose connection turns invalid recorded as failed
 * (I1) and the reserved key id `removed` (I3).
 */
final class ZgeFoldInTest extends TestCase
{
    private Harness $h;

    private ConnectionId $conn;

    private TenantRef $tenant;

    protected function setUp(): void
    {
        $this->h      = Harness::withSnapshot();
        $this->conn   = new ConnectionId($this->h->connect());
        $this->tenant = new TenantRef('acme');
    }

    protected function tearDown(): void
    {
        $this->h->connection->close();
    }

    #[Test]
    public function narrowedListsPageUpToTheCapAndSayWhenTheyAreCut(): void
    {
        $zone    = $this->h->api->addZone(Harness::ACC1, 'big.example');
        $matches = DnsSnapshotReader::SEARCH_SCAN + 100;
        for ($i = 0; $i < $matches; ++$i) {
            $this->h->api->addRecord($zone, ['type' => 'A', 'name' => sprintf('h%04d.big.example', $i), 'content' => '192.0.2.1']);
        }
        $this->h->api->addRecord($zone, ['type' => 'TXT', 'name' => 'big.example', 'content' => 'v=spf1 -all']);
        $this->h->refresher->refreshNow(Harness::system(), $this->conn);
        $id     = $this->h->reader->zones(Harness::ctx())->items[0]->id;
        $filter = new RecordFilter(RecordType::A);

        // The first page reads only what it needs: it knows a next page exists, not how many rows match.
        $first = $this->h->reader->records(Harness::ctx(), $id, $filter, new PageRequest(1, 200));
        self::assertSame([200, 201, false, false, true], [count($first->items), $first->total, $first->exactTotal, $first->truncated, $first->hasMore()]);

        // Paging works up to the cap; the last reachable page says the list was cut.
        $last = $this->h->reader->records(Harness::ctx(), $id, $filter, new PageRequest(DnsSnapshotReader::SEARCH_SCAN / 200, 200));
        self::assertSame([200, false, true, false], [count($last->items), $last->exactTotal, $last->truncated, $last->hasMore()]);
        self::assertSame(sprintf('h%04d.big.example', DnsSnapshotReader::SEARCH_SCAN - 1), $last->items[199]->name);
        $beyond = $this->h->reader->records(Harness::ctx(), $id, $filter, new PageRequest(DnsSnapshotReader::SEARCH_SCAN / 200 + 1, 200));
        self::assertSame([0, true, DnsSnapshotReader::SEARCH_SCAN, false], [count($beyond->items), $beyond->truncated, $beyond->total, $beyond->exactTotal], 'offset + rows shown, nothing from the scan window');
        self::assertSame(DnsSnapshotReader::SEARCH_SCAN, $last->total);

        // A list read to its end has an exact total of permitted rows; a system run reads the store's page.
        $txt = $this->h->reader->records(Harness::ctx(), $id, new RecordFilter(RecordType::TXT));
        self::assertSame([1, true, false], [$txt->total, $txt->exactTotal, $txt->truncated]);
        self::assertSame($matches, $this->h->reader->records(Harness::system(), $id, $filter)->total);
        self::assertSame($matches + 1, $this->h->reader->records(Harness::ctx(), $id)->total, 'unfiltered: the store total');
    }

    #[Test]
    public function hiddenMatchesNeverChangeANarrowedPageItsTotalOrHasMore(): void
    {
        // Two zones that differ only in their hidden matches: the same visible A records, plus 300 hidden A records
        // sorted first in the second one.
        $plain  = $this->h->api->addZone(Harness::ACC1, 'plain.example');
        $mixed  = $this->h->api->addZone(Harness::ACC1, 'mixed.example');
        $hidden = [];
        for ($i = 0; $i < DnsSnapshotReader::SEARCH_SCAN + 100; ++$i) {
            $this->h->api->addRecord($plain, ['type' => 'A', 'name' => sprintf('h%04d.plain.example', $i), 'content' => '192.0.2.1']);
            $this->h->api->addRecord($mixed, ['type' => 'A', 'name' => sprintf('h%04d.mixed.example', $i), 'content' => '192.0.2.1']);
        }
        for ($i = 0; $i < 300; ++$i) {
            $hidden[$this->h->api->addRecord($mixed, ['type' => 'A', 'name' => sprintf('a%04d.mixed.example', $i), 'content' => '192.0.2.9'])] = true;
        }
        $this->h->refresher->refreshNow(Harness::system(), $this->conn);
        $ids = [];
        foreach ($this->h->reader->zones(Harness::ctx())->items as $zone) {
            $ids[$zone->name->value] = $zone->id;
        }
        $this->h->checker->denies = static fn (DnsSubjectRef $s): bool => $s->record instanceof ProviderRecordId && isset($hidden[$s->record->value]);
        $filter                   = new RecordFilter(RecordType::A);
        $shape                    = function (string $zone, int $number) use ($ids, $filter): array {
            $page = $this->h->reader->records(Harness::ctx(), $ids[$zone], $filter, new PageRequest($number, 200));

            return [array_map(static fn (RecordSnapshotView $r): string => explode('.', $r->name)[0], $page->items), $page->total, $page->exactTotal, $page->truncated, $page->hasMore()];
        };

        // A page that found another permitted row, and a page past the cap: identical whatever the hidden count.
        foreach ([1, DnsSnapshotReader::SEARCH_SCAN / 200 + 1] as $number) {
            self::assertSame($shape('plain.example', $number), $shape('mixed.example', $number), 'page ' . $number);
        }
        self::assertSame([DnsSnapshotReader::SEARCH_SCAN, false, true, false], array_slice($shape('mixed.example', DnsSnapshotReader::SEARCH_SCAN / 200 + 1), 1), 'at the cap: offset only, never 2000 minus the hidden matches');
    }

    #[Test]
    public function objectLevelDeniesAnswerNotFoundEverywhere(): void
    {
        $shop   = $this->h->api->addZone(Harness::ACC1, 'shop.example');
        $record = $this->h->api->addRecord($shop, ['type' => 'A', 'name' => 'www.shop.example', 'content' => '192.0.2.1']);
        $hidden = new ConnectionId($this->h->connect('acme', 'Hidden'));
        $this->h->refresher->refreshNow(Harness::system(), $this->conn);
        $this->h->refresher->refreshNow(Harness::system(), $hidden);
        $this->h->checker->denies = static fn (DnsSubjectRef $s): bool => $s->zone?->value === $shop || $s->connection->equals($hidden);

        foreach ([
            fn (): Page => $this->h->records->listLive(Harness::ctx(), $this->conn, new ProviderZoneId($shop)),
            fn (): RecordWriteResult => $this->h->records->delete(Harness::ctx(), $this->conn, new ProviderZoneId($shop), new ProviderRecordId($record)),
            fn (): ZoneWriteResult => $this->h->zones->delete(Harness::ctx(), $this->conn, new ProviderZoneId($shop), new ZoneDeletion(new ZoneName('shop.example'))),
            fn (): Page => $this->h->zones->listLive(Harness::ctx(), $hidden),
            fn (): bool => $this->h->refresher->request(Harness::ctx(), $hidden),
        ] as $call) {
            try {
                $call();
                self::fail('an object-level deny is "not found"');
            } catch (DnsNotFoundException) {
            }
        }
        self::assertArrayHasKey($record, $this->h->api->records($shop), 'nothing was deleted at the provider');

        // A filter on a hidden connection lists nothing, like one on an unknown connection.
        self::assertSame(0, $this->h->reader->zones(Harness::ctx(), new ZoneFilter($hidden))->total);
        self::assertSame(0, $this->h->reader->zones(Harness::ctx(), new ZoneFilter(new ConnectionId('0190a000-0000-7000-8000-00000000000f')))->total);

        // A visible object whose write a listener refuses stays "forbidden" (ZGH-L3).
        $this->h->checker->denies = static fn (DnsSubjectRef $s, DnsPermission $p): bool => $p !== DnsPermission::View && $s->zone?->value === $shop;
        self::assertCount(1, $this->h->records->listLive(Harness::ctx(), $this->conn, new ProviderZoneId($shop))->items);
        try {
            $this->h->records->delete(Harness::ctx(), $this->conn, new ProviderZoneId($shop), new ProviderRecordId($record));
            self::fail('forbidden');
        } catch (DnsAccessDeniedException $e) {
            self::assertSame(DnsAccessDeniedException::PERMISSION, $e->reason);
        }

        // The permission itself refused stays "forbidden".
        $this->h->checker->grants = ['*|*|' . DnsPermission::View->value];
        try {
            $this->h->records->delete(Harness::ctx(), $this->conn, new ProviderZoneId($shop), new ProviderRecordId($record));
            self::fail('forbidden');
        } catch (DnsAccessDeniedException $e) {
            self::assertSame(DnsAccessDeniedException::PERMISSION, $e->reason);
        }
    }

    #[Test]
    public function theScheduledTickPurgesEvenWhenItsRequestsFail(): void
    {
        $removing = new ConnectionId($this->h->connect('acme', 'Old'));
        $this->h->runner->write(fn (): bool => $this->h->eraser->markRemoving($this->tenant, $removing, 1, $this->h->clock->now()));
        $handler = new RefreshAllDnsConnectionsHandler($this->h->refresher, $this->h->maintenance, $this->h->logger);

        // Write 1 is the active connection's request: it fails, the purge still runs.
        $this->h->runner->failNext(1);
        self::assertSame(0, $handler(new RefreshAllDnsConnections()));
        self::assertTrue($this->h->logger->has('DNS kit could not send every scheduled refresh request; the next tick sends them.'));
        self::assertNull($this->h->store->find($this->tenant, $removing), 'purged');
    }

    #[Test]
    public function aConnectionFoundInvalidDuringARunRecordsAFailedRun(): void
    {
        $this->h->api->addZone(Harness::ACC1, 'example.com');
        $this->h->sleeper->onSleep = function (int $wait): void {
            if ($wait === 1) {
                $this->h->runner->write(fn () => $this->h->store->markInvalid($this->tenant, $this->conn, $this->h->clock->now()));
            }
        };
        $report                    = $this->h->refresher->refreshNow(Harness::system(), $this->conn);
        $this->h->sleeper->onSleep = null;

        self::assertSame([RefreshOutcome::Failed, DnsAuthenticationException::CODE], [$report->outcome, $report->errorCode]);
        $state = $this->h->snapshot->state($this->tenant, $this->conn);
        self::assertSame([RefreshStatus::Failed, DnsAuthenticationException::CODE, null], [$state?->status, $state?->lastErrorCode, $state?->leaseUntil], 'recorded, lease freed');
        self::assertSame(ConnectionStatus::Invalid, $this->h->store->find($this->tenant, $this->conn)?->status);
    }

    #[Test]
    public function theKeyIdRemovedIsReserved(): void
    {
        foreach ([
            static fn (): SodiumDnsSecretBox => new SodiumDnsSecretBox([SealedSecret::REMOVED => random_bytes(32)], SealedSecret::REMOVED),
            fn (): DoctrineEncryptDnsSecretBox => new DoctrineEncryptDnsSecretBox($this->createStub(EncryptorRegistryInterface::class), null, false, SealedSecret::REMOVED),
        ] as $build) {
            try {
                $build();
                self::fail('reserved');
            } catch (LogicException $e) {
                self::assertStringContainsString('removed', $e->getMessage());
            }
        }
    }
}

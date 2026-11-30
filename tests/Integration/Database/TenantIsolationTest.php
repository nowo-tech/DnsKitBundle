<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Integration\Database;

use Nowo\DnsKitBundle\Domain\Dto\ConnectionView;
use Nowo\DnsKitBundle\Domain\Dto\Page;
use Nowo\DnsKitBundle\Domain\Dto\RecordInput;
use Nowo\DnsKitBundle\Domain\Dto\RecordPatch;
use Nowo\DnsKitBundle\Domain\Dto\RecordWriteResult;
use Nowo\DnsKitBundle\Domain\Dto\ZoneDeletion;
use Nowo\DnsKitBundle\Domain\Dto\ZoneDetails;
use Nowo\DnsKitBundle\Domain\Dto\ZoneWriteResult;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;
use Nowo\DnsKitBundle\Domain\Exception\DnsSecretUnsealException;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\ConnectionLabel;
use Nowo\DnsKitBundle\Domain\Value\ProviderRecordId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\RecordContent;
use Nowo\DnsKitBundle\Domain\Value\RecordName;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\DnsKitBundle\Domain\Value\Ttl;
use Nowo\DnsKitBundle\Domain\Value\ZoneName;
use Nowo\DnsKitBundle\Infrastructure\Dbal\TableNames;
use Nowo\DnsKitBundle\Tests\Support\Harness;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_map;
use function count;

/**
 * Tenant isolation (contract sections 6, 8, 19; Q-DNS-14): two tenants with look-alike ids (`ORG-1` / `org-1`)
 * connect the same Cloudflare account and see the same zone. Every service method called with the other tenant's
 * connection id answers "not found" (`DNS_002`, never "forbidden"), lists never show the other tenant's rows, and a
 * sealed token copied to the other tenant's row does not open.
 */
final class TenantIsolationTest extends TestCase
{
    #[Test]
    public function aForeignConnectionIsNotFound(): void
    {
        $h      = Harness::fresh();
        $mine   = new ConnectionId($h->connect('ORG-1', 'Main'));
        $theirs = new ConnectionId($h->connect('org-1', 'Main'));
        $zone   = new ProviderZoneId($h->api->addZone(Harness::ACC1, 'shared.example'));
        $record = new ProviderRecordId($h->api->addRecord($zone->value, ['type' => 'TXT', 'name' => 'shared.example', 'content' => 'x']));
        $ctx    = Harness::ctx('ORG-1');
        $calls  = [
            static fn (): ConnectionView => $h->connections->replaceToken($ctx, $theirs, $h->token(), 1),
            static fn (): ConnectionView => $h->connections->relabel($ctx, $theirs, new ConnectionLabel('Mine now'), 1),
            static fn () => $h->connections->remove($ctx, $theirs, 1),
            static fn (): ConnectionView => $h->connections->recheck($ctx, $theirs),
            static fn (): Page => $h->zones->listLive($ctx, $theirs),
            static fn (): ZoneDetails => $h->zones->details($ctx, $theirs, $zone),
            static fn (): ZoneWriteResult => $h->zones->create($ctx, $theirs, new ZoneName('other.example')),
            static fn (): ZoneWriteResult => $h->zones->delete($ctx, $theirs, $zone, new ZoneDeletion(new ZoneName('shared.example'))),
            static fn (): Page => $h->records->listLive($ctx, $theirs, $zone),
            static fn (): RecordWriteResult => $h->records->create($ctx, $theirs, $zone, new RecordInput(new RecordName('a.shared.example'), RecordContent::of(RecordType::TXT, 'x'), new Ttl(1))),
            static fn (): RecordWriteResult => $h->records->update($ctx, $theirs, $zone, $record, new RecordPatch(ttl: new Ttl(60))),
            static fn (): RecordWriteResult => $h->records->delete($ctx, $theirs, $zone, $record),
        ];
        $requests = count($h->api->requests);
        foreach ($calls as $call) {
            try {
                $call();
                self::fail('foreign connection');
            } catch (DnsNotFoundException $e) {
                self::assertSame(404, $e->httpStatus());
            }
        }
        self::assertCount($requests, $h->api->requests, 'no provider call for a foreign id');

        // Both tenants work on the same Cloudflare zone through their own connections.
        self::assertCount(1, $h->zones->listLive($ctx, $mine)->items);
        self::assertCount(1, $h->zones->listLive(Harness::ctx('org-1'), $theirs)->items);
        self::assertSame([$mine->value], array_map(static fn (ConnectionView $v): string => $v->id->value, $h->connections->list($ctx)));
        self::assertSame([$theirs->value], array_map(static fn (ConnectionView $v): string => $v->id->value, $h->connections->list(Harness::ctx('org-1'))));
        self::assertNull($h->store->find(new TenantRef('org-1'), $mine));
        $h->connection->close();
    }

    #[Test]
    public function aSealedTokenCopiedToAnotherTenantDoesNotOpen(): void
    {
        $h      = Harness::fresh();
        $mine   = new ConnectionId($h->connect('ORG-1', 'Main'));
        $theirs = new ConnectionId($h->connect('org-1', 'Main'));
        $table  = (new TableNames())->connection();
        $sealed = $h->connection->fetchOne('SELECT token_sealed FROM ' . $table . ' WHERE id = ?', [$mine->value]);
        $h->connection->executeStatement('UPDATE ' . $table . ' SET token_sealed = ? WHERE id = ?', [$sealed, $theirs->value]);
        $this->expectException(DnsSecretUnsealException::class);
        try {
            $h->zones->listLive(Harness::ctx('org-1'), $theirs);
        } finally {
            $h->connection->close();
        }
    }

    #[Test]
    public function lookAlikeTenantIdsAreRefusedNotFolded(): void
    {
        foreach (['ORG-1 ', ' ORG-1', "ORG-1\n", "ORG\u{200B}-1", ''] as $id) {
            try {
                new TenantRef($id);
                self::fail('refused: ' . $id);
            } catch (DnsValidationException $e) {
                self::assertSame('tenant_invalid', $e->reason);
            }
        }
        self::assertFalse((new TenantRef('ORG-1'))->equals(new TenantRef('org-1')));
    }
}

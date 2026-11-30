<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Integration\Database;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Application\ConnectionAccess;
use Nowo\DnsKitBundle\Application\DnsConnectionService;
use Nowo\DnsKitBundle\Application\DnsKitGuard;
use Nowo\DnsKitBundle\Application\DnsWriteExecutor;
use Nowo\DnsKitBundle\Application\ProviderRegistry;
use Nowo\DnsKitBundle\Application\SecretRotation;
use Nowo\DnsKitBundle\Domain\Dto\TokenCheck;
use Nowo\DnsKitBundle\Domain\Enum\ConnectionStatus;
use Nowo\DnsKitBundle\Domain\Enum\TokenStatus;
use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;
use Nowo\DnsKitBundle\Domain\Exception\StaleDnsRecordException;
use Nowo\DnsKitBundle\Domain\Model\ConnectionRecord;
use Nowo\DnsKitBundle\Domain\Port\DnsConnectionStoreInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsWriteLogInterface;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\ConnectionLabel;
use Nowo\DnsKitBundle\Domain\Value\ProviderKey;
use Nowo\DnsKitBundle\Domain\Value\SealedSecret;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\DnsKitBundle\Infrastructure\Dbal\TableNames;
use Nowo\DnsKitBundle\Infrastructure\Secret\SodiumDnsSecretBox;
use Nowo\DnsKitBundle\Infrastructure\Support\SymfonyDnsEventPublisher;
use Nowo\DnsKitBundle\Infrastructure\Support\UuidV7IdGenerator;
use Nowo\DnsKitBundle\Tests\Support\FixedSettings;
use Nowo\DnsKitBundle\Tests\Support\GrantChecker;
use Nowo\DnsKitBundle\Tests\Support\Harness;
use Nowo\DnsKitBundle\Tests\Support\ImmediateRunner;
use Nowo\DnsKitBundle\Tests\Support\RecordingAuditSink;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

use function random_bytes;

/**
 * The key rotation command's service and the version races between a connection's read and its write.
 */
final class RotationAndRacesTest extends TestCase
{
    #[Test]
    public function rotationReSealsUnderTheNewKeyAndReportsTheRest(): void
    {
        $k1    = random_bytes(32);
        $old   = new SodiumDnsSecretBox(['k1' => $k1], 'k1');
        $h     = Harness::fresh($old);
        $first = new ConnectionId($h->connect('acme', 'One'));
        $h->connect('acme', 'Two');
        $h->connect('globex', 'Three');
        $h->connection->executeStatement('UPDATE ' . (new TableNames())->connection() . " SET token_sealed = 'v1.k1.AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA' WHERE label = 'Three'");

        $new      = new SodiumDnsSecretBox(['k1' => $k1, 'k2' => random_bytes(32)], 'k2');
        $rotation = new SecretRotation($h->store, $new, $h->runner, $h->clock);
        $h->runner->failNext(2);
        self::assertSame(['resealed' => 1, 'skipped' => 1, 'invalid' => 1, 'unavailable' => 0], $rotation->rotate(1));
        self::assertSame(['resealed' => 1, 'skipped' => 0, 'invalid' => 1, 'unavailable' => 0], $rotation->rotate(10), 'the skipped one is done; the bad one is reported again');
        self::assertSame(ConnectionStatus::Active, $h->access->load(Harness::ctx(), $first)->status);
        $rows = $h->connection->fetchFirstColumn('SELECT token_key_id FROM ' . (new TableNames())->connection() . ' ORDER BY token_key_id');
        self::assertSame(['k1', 'k2', 'k2'], $rows, 'the invalid one keeps its key and is marked invalid');
        $h->connection->close();
    }

    #[Test]
    public function aVersionThatChangesBetweenReadAndWriteIsStale(): void
    {
        $now    = new DateTimeImmutable('2026-12-01 10:00:00');
        $tenant = new TenantRef('acme');
        $id     = new ConnectionId('01936f2a-0000-7000-8000-000000000001');
        $record = ConnectionRecord::create($id, $tenant, new ProviderKey('cloudflare'), new ConnectionLabel('Main'), new SealedSecret('k1', 'abc'), 'wxyz', new TokenCheck(TokenStatus::Active, null, null, null, [], [], $now), null, $now);
        $store  = $this->createStub(DnsConnectionStoreInterface::class);
        $store->method('find')->willReturnOnConsecutiveCalls($record, $record, $record, null);
        $store->method('update')->willReturn(false);
        $store->method('delete')->willReturn(false);
        $clock   = new MockClock();
        $runner  = new ImmediateRunner();
        $box     = new SodiumDnsSecretBox(['k1' => random_bytes(32)], 'k1');
        $writes  = new DnsWriteExecutor($runner, $this->createStub(DnsWriteLogInterface::class), $store, new SymfonyDnsEventPublisher(), new RecordingAuditSink(), new FixedSettings(), new UuidV7IdGenerator(), $clock);
        $checker = new GrantChecker();
        $service = new DnsConnectionService(new DnsKitGuard($checker, $checker), new ProviderRegistry([]), $store, new ConnectionAccess($store, $box, $runner, $clock), $box, $runner, $writes, new FixedSettings(), new UuidV7IdGenerator(), $clock);

        $ctx = Harness::ctx();
        try {
            $service->relabel($ctx, $id, new ConnectionLabel('Other'), 1);
            self::fail('stale');
        } catch (StaleDnsRecordException) {
        }
        try {
            $service->remove($ctx, $id, 1);
            self::fail('stale');
        } catch (StaleDnsRecordException) {
        }
        $this->expectException(DnsNotFoundException::class);
        $service->remove($ctx, $id, 1);
    }
}

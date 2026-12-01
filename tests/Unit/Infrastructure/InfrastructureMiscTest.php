<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Unit\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\InvalidArgumentException as DbalInvalidArgument;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQL80Platform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\ObjectRepository;
use InvalidArgumentException;
use Nowo\DnsKitBundle\Domain\Dto\DnsAuditEntry;
use Nowo\DnsKitBundle\Domain\Enum\DnsPermission;
use Nowo\DnsKitBundle\Domain\Event\DnsConnectionRemoved;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\ProviderKey;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\DnsKitBundle\Infrastructure\Dbal\ConnectionOnlyRegistry;
use Nowo\DnsKitBundle\Infrastructure\Dbal\DbalValues;
use Nowo\DnsKitBundle\Infrastructure\Dbal\TableNames;
use Nowo\DnsKitBundle\Infrastructure\Doctrine\Entity\DnsConnection;
use Nowo\DnsKitBundle\Infrastructure\Doctrine\Entity\DnsWriteLogEntry;
use Nowo\DnsKitBundle\Infrastructure\Doctrine\SchemaMetadataListener;
use Nowo\DnsKitBundle\Infrastructure\Doctrine\SnapshotEntity\DnsRecordSnapshot;
use Nowo\DnsKitBundle\Infrastructure\Doctrine\SnapshotEntity\DnsRefreshState;
use Nowo\DnsKitBundle\Infrastructure\Doctrine\SnapshotEntity\DnsZoneSnapshot;
use Nowo\DnsKitBundle\Infrastructure\Support\AlwaysEnabledDnsTenantGate;
use Nowo\DnsKitBundle\Infrastructure\Support\PsrLogDnsAuditSink;
use Nowo\DnsKitBundle\Infrastructure\Support\SymfonyDnsEventPublisher;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Command\SchemaCheckCommand;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Security\AllowAllDnsAccessChecker;
use Nowo\DnsKitBundle\Testing\StaticDnsLookup;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use const DNS_A;
use const DNS_AAAA;

/**
 * Small infrastructure pieces: value conversions, the connection-only registry, the mapping listener on MySQL /
 * MariaDB, the read-only entities, the static DNS answer and the schema check without a database.
 */
final class InfrastructureMiscTest extends TestCase
{
    #[Test]
    public function valuesAndRegistry(): void
    {
        self::assertSame([], DbalValues::readJson(null));
        self::assertSame([], DbalValues::readJson('{'));
        self::assertSame([], DbalValues::readJson('"x"'));
        self::assertNull(DbalValues::readInstant('2026'));
        self::assertNull(DbalValues::readInstant('2026-13-45 99:99:99'));
        self::assertSame('2026-12-01 09:00:00', DbalValues::readInstant('2026-12-01 09:00:00.123+00')?->format('Y-m-d H:i:s'));
        self::assertSame('2026-12-01 09:00:00', DbalValues::instant(new DateTimeImmutable('2026-12-01 10:00:00+01:00')));
        self::assertSame(7, DbalValues::int('7'));
        self::assertSame(0, DbalValues::int(null));
        self::assertNull(DbalValues::string(1));
        self::assertSame('nowo_dns_write_log', (new TableNames())->writeLog());

        $connection = $this->createStub(Connection::class);
        $registry   = new ConnectionOnlyRegistry($connection);
        self::assertSame([ConnectionOnlyRegistry::NAME, $connection, [ConnectionOnlyRegistry::NAME => $connection], [ConnectionOnlyRegistry::NAME => ConnectionOnlyRegistry::NAME], ConnectionOnlyRegistry::NAME, [], [], null], [
            $registry->getDefaultConnectionName(), $registry->getConnection(), $registry->getConnections(), $registry->getConnectionNames(), $registry->getDefaultManagerName(), $registry->getManagers(), $registry->getManagerNames(), $registry->getManagerForClass(TenantRef::class),
        ]);
        foreach ([static fn (): ObjectManager => $registry->getManager(), static fn (): ObjectManager => $registry->resetManager(), static fn (): ObjectRepository => $registry->getRepository(TenantRef::class)] as $call) {
            try {
                $call();
                self::fail('no manager');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function theListenerPrefixesAndMakesKeysBinaryOnMysql(): void
    {
        foreach ([[new MySQL80Platform(), 'utf8mb4_0900_bin'], [new MariaDBPlatform(), 'utf8mb4_nopad_bin'], [new PostgreSQLPlatform(), null]] as [$platform, $collation]) {
            $metadata = new ClassMetadata(DnsConnection::class);
            $metadata->setPrimaryTable(['name' => 'dns_connection', 'indexes' => ['dns_connection_tenant_status' => ['columns' => ['tenant_id', 'status']]], 'uniqueConstraints' => ['dns_connection_tenant_label' => ['columns' => ['tenant_id', 'label_key']]]]);
            $metadata->mapField(['fieldName' => 'tenantId', 'type' => 'string', 'columnName' => 'tenant_id', 'length' => 128]);
            $metadata->mapField(['fieldName' => 'label', 'type' => 'string', 'columnName' => 'label', 'length' => 80]);
            $connection = $this->createStub(Connection::class);
            $connection->method('getDatabasePlatform')->willReturn($platform);
            $manager = $this->createStub(EntityManagerInterface::class);
            $manager->method('getConnection')->willReturn($connection);
            (new SchemaMetadataListener('app_'))->loadClassMetadata(new LoadClassMetadataEventArgs($metadata, $manager));
            self::assertSame('app_dns_connection', $metadata->getTableName());
            self::assertArrayHasKey('app_dns_connection_tenant_status', $metadata->table['indexes'] ?? []);
            self::assertArrayHasKey('app_dns_connection_tenant_label', $metadata->table['uniqueConstraints'] ?? []);
            self::assertSame($collation, $metadata->fieldMappings['tenantId']->options['collation'] ?? null);
            self::assertArrayNotHasKey('collation', $metadata->fieldMappings['label']->options ?? []);
        }
        $other = new ClassMetadata(TenantRef::class);
        $other->setPrimaryTable(['name' => 'host_table']);
        (new SchemaMetadataListener('app_'))->loadClassMetadata(new LoadClassMetadataEventArgs($other, $this->createStub(EntityManagerInterface::class)));
        self::assertSame('host_table', $other->getTableName());
    }

    #[Test]
    public function entitiesAndSmallAdapters(): void
    {
        $at         = new DateTimeImmutable('2026-12-01');
        $connection = new DnsConnection('id', 't', 'cloudflare', 'Main', 'main', 1, 'v1.k1.x', 'k1', 'abcd', null, 'active', null, [], [], null, 'active', null, $at, null, $at, 1);
        $log        = new DnsWriteLogEntry('id', 't', 'c', 'zone_created', null, null, null, null, null, 'done', null, null, null, $at);
        $zone       = new DnsZoneSnapshot('id', 't', 'c', 'z', 'example.com', 'example.com', 'active', false, 'full', null, [], [], null, 'a', null, null, null, [], 0, null, null, null, null, 1, null, 1);
        $record     = new DnsRecordSnapshot('id', 't', 'c', 'zid', 'r', 'A', 'example.com', 'example.com', '192.0.2.1', 1, null, true, null, null, null, null, 1, 1);
        $state      = new DnsRefreshState('c', 't', 'idle', 0, null, null, null, null, null, null, null, null, 0, 0, 1);
        self::assertSame(['example.com', 'A', 'idle'], [$zone->name, $record->recordType, $state->status]);
        self::assertSame(['main', 'done'], [$connection->labelKey, $log->outcome]);
        $lookup = new StaticDnsLookup('203.0.113.5');
        self::assertSame(['203.0.113.5'], $lookup->hostByNameL('x'));
        self::assertSame([], $lookup->dnsGetRecord('x', DNS_AAAA));
        self::assertSame('203.0.113.5', $lookup->dnsGetRecord('x', DNS_A)[0]['ip']);
        self::assertTrue((new AllowAllDnsAccessChecker())->isGranted(DnsPermission::Delete, new TenantRef('t'), null));
        self::assertTrue((new AlwaysEnabledDnsTenantGate())->isEnabled(new TenantRef('t')));
        (new PsrLogDnsAuditSink())->record(new DnsAuditEntry('dns.x', new TenantRef('t'), null, new ConnectionId('01936f2a-0000-7000-8000-000000000001'), $at, []));
        (new SymfonyDnsEventPublisher())->publish(new DnsConnectionRemoved(new TenantRef('t'), null, new ConnectionId('01936f2a-0000-7000-8000-000000000001'), $at, new ProviderKey('cloudflare')));
    }

    #[Test]
    public function theSchemaCheckReportsAnUnreadableDatabase(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('createSchemaManager')->willThrowException(new DbalInvalidArgument('down'));
        $tester = new CommandTester(new SchemaCheckCommand($connection, new TableNames()));
        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('cannot be read', $tester->getDisplay());
    }
}

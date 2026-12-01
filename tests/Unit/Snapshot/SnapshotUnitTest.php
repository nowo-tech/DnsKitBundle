<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Unit\Snapshot;

use ArrayObject;
use DateTimeImmutable;
use LogicException;
use Nowo\DnsKitBundle\Application\DnsSnapshotRefresher;
use Nowo\DnsKitBundle\Application\DnsSnapshotRefresherInterface;
use Nowo\DnsKitBundle\Application\RefreshPacer;
use Nowo\DnsKitBundle\Bridge\Messenger\MessengerDnsConnectionPurgeQueue;
use Nowo\DnsKitBundle\Bridge\Messenger\MessengerDnsRefreshQueue;
use Nowo\DnsKitBundle\Bridge\Messenger\PurgeDnsConnection;
use Nowo\DnsKitBundle\Bridge\Messenger\RefreshDnsConnection;
use Nowo\DnsKitBundle\Bridge\Messenger\RefreshDnsConnectionHandler;
use Nowo\DnsKitBundle\Bridge\Scheduler\DnsKitScheduleProvider;
use Nowo\DnsKitBundle\Bridge\Scheduler\RefreshAllDnsConnections;
use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Dto\PageRequest;
use Nowo\DnsKitBundle\Domain\Dto\RecordFilter;
use Nowo\DnsKitBundle\Domain\Dto\RefreshReport;
use Nowo\DnsKitBundle\Domain\Dto\RefreshStateView;
use Nowo\DnsKitBundle\Domain\Dto\SnapshotPage;
use Nowo\DnsKitBundle\Domain\Dto\ZoneFilter;
use Nowo\DnsKitBundle\Domain\Dto\ZoneSnapshotView;
use Nowo\DnsKitBundle\Domain\Enum\DnsPermission;
use Nowo\DnsKitBundle\Domain\Enum\RefreshOutcome;
use Nowo\DnsKitBundle\Domain\Enum\RefreshReason;
use Nowo\DnsKitBundle\Domain\Enum\RefreshStatus;
use Nowo\DnsKitBundle\Domain\Enum\SslMode;
use Nowo\DnsKitBundle\Domain\Enum\ZoneStatus;
use Nowo\DnsKitBundle\Domain\Enum\ZoneType;
use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\DnsSubjectRef;
use Nowo\DnsKitBundle\Domain\Value\ProviderRecordId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\DnsKitBundle\Domain\Value\ZoneName;
use Nowo\DnsKitBundle\Domain\Value\ZoneSnapshotId;
use Nowo\DnsKitBundle\Infrastructure\Support\ClockDnsSleeper;
use Nowo\DnsKitBundle\Infrastructure\Support\DeferredDnsRefreshQueue;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Event\ConnectionAccessCheckEvent;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Event\DnsAccessCheckEvent;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Event\DnsKitEvents;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Event\RecordAccessCheckEvent;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Event\ZoneAccessCheckEvent;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Routing\DnsKitRouteLoader;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Security\EventDnsAccessChecker;
use Nowo\DnsKitBundle\Tests\Support\GrantChecker;
use Nowo\DnsKitBundle\Tests\Support\RecordingLogger;
use Nowo\DnsKitBundle\Tests\Support\RecordingSleeper;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Trigger\CronExpressionTrigger;

use function array_keys;
use function in_array;
use function iterator_to_array;
use function str_repeat;

/**
 * The 0.2.0 value objects, the pacer, the queues and bridges, the access-check events and the route loader, without
 * a database.
 */
final class SnapshotUnitTest extends TestCase
{
    private const ID = '0190a000-0000-7000-8000-000000000001';

    #[Test]
    public function pagesAndFiltersAreValidated(): void
    {
        $page = new PageRequest(3, 20);
        self::assertSame(40, $page->offset());
        self::assertSame([1, 3, 1], [(new SnapshotPage([], 0, $page))->pages(), (new SnapshotPage([], 41, $page))->pages(), (new SnapshotPage([], 20, $page))->pages()]);
        foreach ([[0, 10], [1, 0], [1, 201], [10001, 10]] as [$number, $size]) {
            try {
                new PageRequest($number, $size);
                self::fail('page_invalid');
            } catch (DnsValidationException $e) {
                self::assertSame('page_invalid', $e->reason);
            }
        }
        self::assertSame('shop', (new ZoneFilter(search: '  shop '))->search);
        self::assertSame('www', (new RecordFilter(search: ' www'))->search);
        foreach ([static fn (): ZoneFilter => new ZoneFilter(search: str_repeat('a', 101)), static fn (): ZoneFilter => new ZoneFilter(search: "a\x00b"), static fn (): RecordFilter => new RecordFilter(search: "a\nb"), static fn (): ZoneFilter => new ZoneFilter(expiringWithinDays: -1), static fn (): ZoneFilter => new ZoneFilter(expiringWithinDays: 4000)] as $make) {
            try {
                $make();
                self::fail('invalid');
            } catch (DnsValidationException) {
            }
        }
        $this->expectException(DnsNotFoundException::class);
        new ZoneSnapshotId('not-a-uuid');
    }

    #[Test]
    public function viewsAnswerTheUiQuestions(): void
    {
        $now  = new DateTimeImmutable('2026-12-01 10:00:00');
        $zone = new ZoneSnapshotView(new ZoneSnapshotId(self::ID), new ConnectionId(self::ID), new ProviderZoneId('z1'), new ZoneName('example.com'), ZoneStatus::Active, false, ZoneType::Full, null, [], [], null, 'acc', null, SslMode::Flexible, new DateTimeImmutable('2026-12-20'), [], 0, null, null, null, null, 1);
        self::assertTrue($zone->hasWeakSsl());
        self::assertTrue($zone->expiresWithin(30, $now));
        self::assertFalse($zone->expiresWithin(5, $now));
        self::assertFalse($zone->isDeleted());
        self::assertTrue((new ZoneSnapshotId(self::ID))->equals(new ZoneSnapshotId(self::ID)));
        $state = new RefreshStateView(new ConnectionId(self::ID), RefreshStatus::Running, 3, $now->modify('+1 minute'), null, $now->modify('-2 days'), null, null, [], null, 0, 0, 1);
        self::assertTrue($state->isRunning($now));
        self::assertFalse($state->isRunning($now->modify('+2 minutes')));
        self::assertTrue($state->isStale(24, $now));
        self::assertFalse($state->isStale(72, $now));
        $report = RefreshReport::skipped(new ConnectionId(self::ID), RefreshReport::SKIP_GATE);
        self::assertSame([RefreshOutcome::Skipped, 'gate', null], [$report->outcome, $report->skipReason, $report->errorCode]);
    }

    #[Test]
    public function thePacerSpacesCallsPerConnection(): void
    {
        $clock   = new MockClock('2026-12-01 10:00:00');
        $sleeper = new RecordingSleeper($clock);
        $pacer   = new RefreshPacer(4, $clock, $sleeper);
        $pacer->take();
        $pacer->take(2);
        $pacer->take();
        self::assertSame(4, $pacer->calls());
        self::assertSame([0.25, 0.5], $sleeper->waits);
        $clock->sleep(10);
        $pacer->take();
        self::assertCount(2, $sleeper->waits, 'no wait after a pause');
        (new ClockDnsSleeper($clock))->sleep(-1.0);
        (new ClockDnsSleeper($clock))->sleep(0.5);
        self::assertSame('10:00:11.250000', $clock->now()->format('H:i:s.u'));
    }

    #[Test]
    public function queuesAndBridgesCarryIdsOnly(): void
    {
        $bus = new class implements MessageBusInterface {
            /** @var list<object> */
            public array $sent = [];

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->sent[] = $message;

                return new Envelope($message);
            }
        };
        $tenant = new TenantRef('acme');
        (new MessengerDnsRefreshQueue($bus))->enqueue($tenant, new ConnectionId(self::ID), RefreshReason::Write);
        (new DeferredDnsRefreshQueue())->enqueue($tenant, new ConnectionId(self::ID), RefreshReason::Write);
        self::assertEquals([new RefreshDnsConnection('acme', self::ID, 'write')], $bus->sent);

        $refresher = new class implements DnsSnapshotRefresherInterface {
            /** @var list<array{0: DnsCommandContext, 1: string, 2: RefreshReason}> */
            public array $runs = [];

            public function request(DnsCommandContext $context, ConnectionId $connection): bool
            {
                return true;
            }

            public function refreshNow(DnsCommandContext $context, ConnectionId $connection, RefreshReason $reason = RefreshReason::Manual): RefreshReport
            {
                $this->runs[] = [$context, $connection->value, $reason];

                return RefreshReport::skipped($connection, RefreshReport::SKIP_RUNNING);
            }

            public function refreshTenant(DnsCommandContext $context): array
            {
                return [];
            }
        };
        $logger  = new RecordingLogger();
        $handler = new RefreshDnsConnectionHandler($refresher, $logger);
        self::assertInstanceOf(RefreshReport::class, $handler(new RefreshDnsConnection('acme', self::ID, 'bogus')));
        self::assertTrue($refresher->runs[0][0]->system);
        self::assertSame(RefreshReason::Manual, $refresher->runs[0][2]);
        self::assertNull($handler(new RefreshDnsConnection('acme', 'not-an-id', 'write')));
        (new MessengerDnsConnectionPurgeQueue($bus))->enqueue($tenant, new ConnectionId(self::ID));
        self::assertEquals(new PurgeDnsConnection('acme', self::ID), $bus->sent[1]);
        $inTransaction = new RefreshDnsConnectionHandler(new class implements DnsSnapshotRefresherInterface {
            public function request(DnsCommandContext $context, ConnectionId $connection): bool
            {
                return false;
            }

            public function refreshNow(DnsCommandContext $context, ConnectionId $connection, RefreshReason $reason = RefreshReason::Manual): RefreshReport
            {
                throw new LogicException('inside a transaction');
            }

            public function refreshTenant(DnsCommandContext $context): array
            {
                return [];
            }
        });
        try {
            $inTransaction(new RefreshDnsConnection('acme', self::ID, 'write'));
            self::fail('unrecoverable');
        } catch (UnrecoverableMessageHandlingException $e) {
            self::assertInstanceOf(LogicException::class, $e->getPrevious());
        }
        self::assertTrue($logger->has('DNS kit dropped a malformed refresh message.'));

        $schedule = (new DnsKitScheduleProvider('17 */6 * * *'))->getSchedule();
        $messages = $schedule->getRecurringMessages();
        self::assertCount(1, $messages);
        self::assertInstanceOf(CronExpressionTrigger::class, $messages[0]->getTrigger());
        self::assertInstanceOf(RefreshAllDnsConnections::class, iterator_to_array($messages[0]->getMessages(new MessageContext('nowo_dns_kit', 'id', $messages[0]->getTrigger(), new DateTimeImmutable())))[0]);
        self::assertTrue((new ReflectionClass(DnsSnapshotRefresher::class))->isFinal());
    }

    #[Test]
    public function accessCheckEventsLetListenersGrantOrDenyAndDenyWins(): void
    {
        $tenant     = new TenantRef('acme');
        $actor      = new ActorRef('alice');
        $connection = new ConnectionId(self::ID);
        $dispatcher = new EventDispatcher();
        $checker    = new EventDnsAccessChecker(new GrantChecker(['acme|alice|view']), $dispatcher);
        self::assertTrue($checker->isGranted(DnsPermission::View, $tenant, $actor));
        self::assertFalse($checker->isGranted(DnsPermission::Delete, $tenant, $actor, new DnsSubjectRef($connection)));

        /** @var ArrayObject<string, list<string>> $log */
        $log = new ArrayObject(['seen' => [], 'denied' => []]);
        foreach ([DnsKitEvents::CONNECTION_ACCESS_CHECK, DnsKitEvents::ZONE_ACCESS_CHECK, DnsKitEvents::RECORD_ACCESS_CHECK] as $name) {
            $dispatcher->addListener($name, static function (DnsAccessCheckEvent $event) use ($log): void {
                $log['seen'] = [...(array) $log['seen'], $event->name()];
                if (in_array($event->name(), (array) $log['denied'], true)) {
                    $event->deny();
                    $event->grant();
                }
            });
        }
        $zone   = new DnsSubjectRef($connection, new ProviderZoneId('z1'));
        $record = new DnsSubjectRef($connection, new ProviderZoneId('z1'), new ProviderRecordId('r1'));

        // The chain: connection, then zone, then record.
        self::assertTrue($checker->isGranted(DnsPermission::View, $tenant, $actor, $record));
        self::assertSame([DnsKitEvents::CONNECTION_ACCESS_CHECK, DnsKitEvents::ZONE_ACCESS_CHECK, DnsKitEvents::RECORD_ACCESS_CHECK], $log['seen']);

        // A connection deny covers its zones and records (ZFY-F2); the chain stops there.
        $log['seen']   = [];
        $log['denied'] = [DnsKitEvents::CONNECTION_ACCESS_CHECK];
        self::assertFalse($checker->isGranted(DnsPermission::View, $tenant, $actor, $record));
        self::assertFalse($checker->isGranted(DnsPermission::View, $tenant, $actor, $zone));
        self::assertSame([DnsKitEvents::CONNECTION_ACCESS_CHECK, DnsKitEvents::CONNECTION_ACCESS_CHECK], $log['seen']);
        $log['denied'] = [DnsKitEvents::RECORD_ACCESS_CHECK];
        self::assertFalse($checker->isGranted(DnsPermission::View, $tenant, $actor, $record), 'a record deny');
        self::assertTrue($checker->isGranted(DnsPermission::View, $tenant, $actor, $zone));

        // A grant at one level carries down the chain.
        $granting = new EventDispatcher();
        $granting->addListener(DnsKitEvents::CONNECTION_ACCESS_CHECK, static fn (DnsAccessCheckEvent $event) => $event->grant());
        $grantedBy = new EventDnsAccessChecker(new GrantChecker([]), $granting);
        self::assertTrue($grantedBy->isGranted(DnsPermission::Delete, $tenant, $actor, $record));
        self::assertSame([ConnectionAccessCheckEvent::class], DnsAccessCheckEvent::chain(null));
        self::assertSame([ConnectionAccessCheckEvent::class, ZoneAccessCheckEvent::class, RecordAccessCheckEvent::class], DnsAccessCheckEvent::chain($record));

        $event = new ConnectionAccessCheckEvent(DnsPermission::Edit, $tenant, null, null, true);
        self::assertFalse($event->isDenied());
        $event->deny();
        self::assertTrue($event->isDenied());
        self::assertFalse($event->isGranted());
    }

    #[Test]
    public function theRouteLoaderServesThePagesOnlyWhenEnabled(): void
    {
        self::assertTrue((new DnsKitRouteLoader(true, '/dns'))->supports('.', DnsKitRouteLoader::TYPE));
        self::assertFalse((new DnsKitRouteLoader(true, '/dns'))->supports('.', 'yaml'));
        self::assertCount(0, (new DnsKitRouteLoader(false, '/dns'))->load('.'));
        $routes = (new DnsKitRouteLoader(true, '/admin/dns/'))->load('.');
        self::assertCount(9, $routes);
        self::assertSame('/admin/dns', $routes->get('nowo_dns_kit_connections')?->getPath());
        self::assertSame(['POST'], $routes->get('nowo_dns_kit_connection_refresh')?->getMethods());
        self::assertSame('/', (new DnsKitRouteLoader(true, ''))->load('.')->get('nowo_dns_kit_connections')?->getPath());
        self::assertContains('nowo_dns_kit_zone', array_keys($routes->all()));
    }
}

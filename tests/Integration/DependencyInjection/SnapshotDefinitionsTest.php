<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Integration\DependencyInjection;

use Doctrine\Bundle\DoctrineBundle\DependencyInjection\DoctrineExtension;
use Nowo\DnsKitBundle\Application\DnsSnapshotRefresher;
use Nowo\DnsKitBundle\Bridge\Messenger\MessengerDnsConnectionPurgeQueue;
use Nowo\DnsKitBundle\Bridge\Messenger\MessengerDnsRefreshQueue;
use Nowo\DnsKitBundle\Bridge\Scheduler\DnsKitScheduleProvider;
use Nowo\DnsKitBundle\Domain\Port\DnsAccessCheckerInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsRefreshQueueInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsSnapshotStoreInterface;
use Nowo\DnsKitBundle\Infrastructure\Support\DeferredDnsConnectionPurgeQueue;
use Nowo\DnsKitBundle\Infrastructure\Support\DeferredDnsRefreshQueue;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Controller\DnsKitController;
use Nowo\DnsKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler\DnsKitPass;
use Nowo\DnsKitBundle\Infrastructure\Symfony\DependencyInjection\ConfigurationTree;
use Nowo\DnsKitBundle\Infrastructure\Symfony\DependencyInjection\ServiceDefinitions;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Routing\DnsKitRouteLoader;
use Nowo\DnsKitBundle\NowoDnsKitBundle;
use Nowo\DnsKitBundle\Tests\Support\Dig;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\Messenger\MessageBusInterface;

use function json_encode;

/**
 * The 0.2.0 composition root without a kernel: the snapshot, refresh queue, Scheduler and UI switches, the pass's
 * choices, the configuration rules and the conditional snapshot mapping.
 */
final class SnapshotDefinitionsTest extends TestCase
{
    #[Test]
    public function theSnapshotIsOffByDefaultAndItsServicesFollowTheSwitches(): void
    {
        $off = new ContainerBuilder();
        ServiceDefinitions::register($off, $this->config([]));
        self::assertFalse($off->hasAlias(DnsSnapshotStoreInterface::class));
        self::assertFalse($off->hasDefinition(DnsKitController::class));
        self::assertSame([false, '/dns'], [$off->getDefinition(DnsKitRouteLoader::class)->getArgument(0), $off->getDefinition(DnsKitRouteLoader::class)->getArgument(1)]);
        self::assertTrue($off->hasDefinition('Nowo\DnsKitBundle\Infrastructure\Symfony\Command\TenantEraseCommand'));
        self::assertFalse($off->hasDefinition('Nowo\DnsKitBundle\Infrastructure\Symfony\Command\RefreshCommand'));

        $on = new ContainerBuilder();
        ServiceDefinitions::register($on, $this->config(['snapshot' => ['enabled' => true], 'refresh' => ['scheduler' => ['enabled' => true, 'cron' => '0 3 * * *']], 'ui' => ['enabled' => true, 'layout' => 'base.html.twig']]));
        self::assertTrue($on->hasDefinition(DnsSnapshotRefresher::class));
        self::assertSame(ServiceDefinitions::QUEUE_AUTO, (string) $on->getAlias(DnsRefreshQueueInterface::class));
        self::assertSame(['0 3 * * *'], $on->getDefinition(DnsKitScheduleProvider::class)->getArguments());
        self::assertSame([['name' => 'nowo_dns_kit']], $on->getDefinition(DnsKitScheduleProvider::class)->getTag('scheduler.schedule_provider'));
        self::assertTrue($on->getDefinition(DnsKitController::class)->isPublic());
        self::assertTrue($on->hasDefinition('Nowo\DnsKitBundle\Infrastructure\Symfony\Command\SnapshotPurgeCommand'));

        foreach (['none' => DeferredDnsRefreshQueue::class, 'messenger' => MessengerDnsRefreshQueue::class] as $queue => $class) {
            $container = new ContainerBuilder();
            ServiceDefinitions::register($container, $this->config(['snapshot' => ['enabled' => true], 'refresh' => ['queue' => $queue]]));
            self::assertSame($class, (string) $container->getAlias(DnsRefreshQueueInterface::class));
        }
    }

    #[Test]
    public function thePassPicksTheQueueAndTheGuardChecker(): void
    {
        $withBus = $this->registered(['snapshot' => ['enabled' => true]]);
        $withBus->setDefinition(MessageBusInterface::class, new Definition(MessageBusInterface::class));
        $withBus->setDefinition('event_dispatcher', new Definition('stdClass'));
        (new DnsKitPass())->process($withBus);
        self::assertSame(MessengerDnsRefreshQueue::class, (string) $withBus->getAlias(ServiceDefinitions::QUEUE_AUTO));
        self::assertTrue($withBus->hasDefinition(ServiceDefinitions::GUARD_CHECKER));

        $bare = $this->registered(['snapshot' => ['enabled' => true]]);
        (new DnsKitPass())->process($bare);
        self::assertSame(DeferredDnsRefreshQueue::class, (string) $bare->getAlias(ServiceDefinitions::QUEUE_AUTO));
        self::assertFalse($bare->hasDefinition(MessengerDnsRefreshQueue::class));
        self::assertSame(DnsAccessCheckerInterface::class, (string) $bare->getAlias(ServiceDefinitions::GUARD_CHECKER), 'no dispatcher, no access-check events');

        self::assertSame(MessengerDnsConnectionPurgeQueue::class, (string) $withBus->getAlias(ServiceDefinitions::PURGE_AUTO));
        self::assertSame(DeferredDnsConnectionPurgeQueue::class, (string) $bare->getAlias(ServiceDefinitions::PURGE_AUTO));

        // ZFY-F5: the pages need form CSRF protection.
        $pages = $this->registered(['snapshot' => ['enabled' => true], 'ui' => ['enabled' => true]]);
        try {
            (new DnsKitPass())->process($pages);
            self::fail('no CSRF');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('CSRF', $e->getMessage());
        }
        $pages->setDefinition('form.type_extension.csrf', new Definition('stdClass'));
        (new DnsKitPass())->process($pages);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('framework.messenger');
        (new DnsKitPass())->process($this->registered(['snapshot' => ['enabled' => true], 'refresh' => ['queue' => 'messenger']]));
    }

    #[Test]
    public function theTreeRefusesInconsistentSwitches(): void
    {
        foreach ([
            ['ui' => ['enabled' => true]],
            ['refresh' => ['scheduler' => ['enabled' => true]]],
            ['refresh' => ['scheduler' => ['cron' => 'every day']]],
            ['ui' => ['path_prefix' => 'dns']],
            ['refresh' => ['queue' => 'kafka']],
            ['outbound' => ['max_requests_per_second' => 21]],
            ['refresh' => ['lease_seconds' => 10]],
            ['snapshot' => ['enabled' => true], 'refresh' => ['queue' => 'none', 'scheduler' => ['enabled' => true]]],
        ] as $bad) {
            try {
                $this->config($bad);
                self::fail('refused: ' . json_encode($bad));
            } catch (InvalidConfigurationException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame('', Dig::in($this->config(['snapshot' => ['enabled' => true], 'ui' => ['enabled' => true, 'path_prefix' => '']]), 'ui', 'path_prefix'));
    }

    #[Test]
    public function theSnapshotMappingIsPrependedOnlyWhenEnabled(): void
    {
        $bundle = new NowoDnsKitBundle();
        $cases  = [
            [['snapshot' => ['enabled' => true], 'doctrine' => ['mapping' => 'attribute']], true],
            [['snapshot' => ['enabled' => false]], false],
        ];
        foreach ($cases as [$config, $mapped]) {
            $container = new ContainerBuilder();
            $container->registerExtension(new DoctrineExtension());
            $extension = $bundle->getContainerExtension();
            self::assertNotNull($extension);
            $container->registerExtension($extension);
            $container->loadFromExtension('nowo_dns_kit', $config);
            $loader     = new PhpFileLoader($container, new FileLocator(__DIR__));
            $instanceof = [];
            $bundle->prependExtension(new ContainerConfigurator($container, $loader, $instanceof, __FILE__, __FILE__), $container);
            self::assertSame($mapped, Dig::in($container->getExtensionConfig('doctrine'), 0, 'orm', 'entity_managers', 'default', 'mappings', NowoDnsKitBundle::SNAPSHOT_MAPPING_NAME, 'type') !== null);
        }
    }

    /**
     * A container with the kit registered.
     *
     * @param array<string, mixed> $config
     */
    private function registered(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder();
        ServiceDefinitions::register($container, $this->config($config));

        return $container;
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function config(array $config): array
    {
        $tree = new TreeBuilder('nowo_dns_kit');
        ConfigurationTree::define($tree->getRootNode());

        /** @var array<string, mixed> $processed */
        $processed = (new Processor())->process($tree->buildTree(), [['secrets' => ['keys' => ['k1' => 'x'], 'current_key_id' => 'k1']], $config]);

        return $processed;
    }
}

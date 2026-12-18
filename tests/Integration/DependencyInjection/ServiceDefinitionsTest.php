<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Integration\DependencyInjection;

use Doctrine\Bundle\DoctrineBundle\DependencyInjection\DoctrineExtension;
use InvalidArgumentException;
use Nowo\DnsKitBundle\Bridge\DoctrineEncrypt\DoctrineEncryptDnsSecretBox;
use Nowo\DnsKitBundle\Bridge\InstanceSettings\DnsKitSettingsSection;
use Nowo\DnsKitBundle\Domain\Port\DnsSecretBoxInterface;
use Nowo\DnsKitBundle\Infrastructure\Cloudflare\Backoff;
use Nowo\DnsKitBundle\Infrastructure\Cloudflare\CloudflareClient;
use Nowo\DnsKitBundle\Infrastructure\Secret\SodiumDnsSecretBox;
use Nowo\DnsKitBundle\Infrastructure\Symfony\DependencyInjection\ConfigurationTree;
use Nowo\DnsKitBundle\Infrastructure\Symfony\DependencyInjection\ServiceDefinitions;
use Nowo\DnsKitBundle\NowoDnsKitBundle;
use Nowo\DnsKitBundle\Tests\Support\Dig;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The composition root without a kernel: the configuration tree's rules, the box choices, the Instance Settings
 * section and the Doctrine mapping prepend.
 */
final class ServiceDefinitionsTest extends TestCase
{
    #[Test]
    public function boxChoicesAndTheInstanceSettingsSection(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', ['NowoInstanceSettingsBundle' => 'x']);
        ServiceDefinitions::register($container, $this->config(['secrets' => ['box' => 'doctrine_encrypt'], 'instance_settings' => ['enabled' => true]]));
        self::assertSame(DoctrineEncryptDnsSecretBox::class, (string) $container->getAlias(DnsSecretBoxInterface::class));
        self::assertTrue($container->getDefinition(DnsKitSettingsSection::class)->hasTag('nowo_instance_settings.section'));

        $container = new ContainerBuilder();
        ServiceDefinitions::register($container, $this->config(['secrets' => ['box' => 'app.box'], 'providers' => ['cloudflare' => ['enabled' => false]]]));
        self::assertSame('app.box', (string) $container->getAlias(DnsSecretBoxInterface::class));
        self::assertFalse($container->hasDefinition('Nowo\DnsKitBundle\Infrastructure\Cloudflare\CloudflareDnsProvider'));
        self::assertFalse($container->hasDefinition(DnsKitSettingsSection::class));
    }

    /**
     * 0.3.1: the adapter sends through `nowo_dns_kit.http_client`, its own client by default or an alias of
     * `providers.cloudflare.http_client`, so a host can decorate or replace it (third-party call logs).
     */
    #[Test]
    public function theHttpClientServiceCanBeReplaced(): void
    {
        $container = new ContainerBuilder();
        ServiceDefinitions::register($container, $this->config([]));
        self::assertTrue($container->hasDefinition(ServiceDefinitions::HTTP_CLIENT));
        $argument = $container->getDefinition(CloudflareClient::class)->getArgument(0);
        self::assertInstanceOf(Reference::class, $argument);
        self::assertSame(ServiceDefinitions::HTTP_CLIENT, (string) $argument);

        $container = new ContainerBuilder();
        ServiceDefinitions::register($container, $this->config(['providers' => ['cloudflare' => ['http_client' => 'app.logged_http_client']]]));
        self::assertSame('app.logged_http_client', (string) $container->getAlias(ServiceDefinitions::HTTP_CLIENT));
        $argument = $container->getDefinition(CloudflareClient::class)->getArgument(0);
        self::assertInstanceOf(Reference::class, $argument);
        self::assertSame(ServiceDefinitions::HTTP_CLIENT, (string) $argument);
    }

    /**
     * Audit ZFN-I2: `outbound.backoff` fixes who may wait (auto: the SAPI on every call). Audit ZFN-I4: a literal key
     * map is refused in production.
     */
    #[Test]
    public function theBackoffModeAndTheProductionKeys(): void
    {
        foreach (['auto' => null, 'always' => true, 'never' => false] as $mode => $canWait) {
            $container = new ContainerBuilder();
            ServiceDefinitions::register($container, $this->config(['outbound' => ['backoff' => $mode]]));
            self::assertSame($canWait, $container->getDefinition(Backoff::class)->getArgument(0));
        }

        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'prod');
        try {
            ServiceDefinitions::register($container, $this->config([]));
            self::fail('a literal key map in prod');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('%env(json:NOWO_DNS_KIT_KEYS)%', $e->getMessage());
        }
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'prod');
        ServiceDefinitions::register($container, $this->config(['secrets' => ['keys' => '%env(json:NOWO_DNS_KIT_KEYS)%']]));
        self::assertTrue($container->hasDefinition(SodiumDnsSecretBox::class));
    }

    #[Test]
    public function theTreeRefusesBadValues(): void
    {
        foreach ([
            ['doctrine' => ['table_prefix' => 'Bad-Prefix']],
            ['secrets' => ['keys' => ['a', 'b']]],
            ['outbound' => ['timeout' => 0]],
            ['limits' => ['max_connections_per_tenant' => 101]],
            ['unknown' => true],
            ['outbound' => ['backoff' => 'sometimes']],
        ] as $bad) {
            try {
                $this->config($bad);
                self::fail('refused');
            } catch (InvalidConfigurationException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame('%env(json:NOWO_DNS_KIT_KEYS)%', Dig::in($this->config(['secrets' => ['keys' => '%env(json:NOWO_DNS_KIT_KEYS)%']]), 'secrets', 'keys'));
    }

    #[Test]
    public function theMappingIsPrependedOnTheRightManager(): void
    {
        $bundle = new NowoDnsKitBundle();
        $none   = new ContainerBuilder();
        $bundle->prependExtension($this->configurator($none), $none);
        self::assertSame([], $none->getExtensionConfig('doctrine'));

        foreach ([
            [[['orm' => ['default_entity_manager' => 'main']]], [], 'main', 'xml'],
            [[['orm' => ['entity_managers' => ['first' => [], 'second' => []]]]], [['doctrine' => ['mapping' => 'attribute']]], 'first', 'attribute'],
            [[], [['doctrine' => ['entity_manager' => 'dns']], ['doctrine' => ['entity_manager' => '']]], 'default', 'xml'],
        ] as [$doctrine, $kit, $manager, $type]) {
            $container = new ContainerBuilder();
            $container->registerExtension(new DoctrineExtension());
            $extension = $bundle->getContainerExtension();
            self::assertNotNull($extension);
            $container->registerExtension($extension);
            foreach ($doctrine as $config) {
                $container->prependExtensionConfig('doctrine', $config);
            }
            foreach ($kit as $config) {
                $container->loadFromExtension('nowo_dns_kit', $config);
            }
            $bundle->prependExtension($this->configurator($container), $container);
            self::assertSame($type, Dig::in($container->getExtensionConfig('doctrine'), 0, 'orm', 'entity_managers', $manager, 'mappings', NowoDnsKitBundle::MAPPING_NAME, 'type'));
        }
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

    private function configurator(ContainerBuilder $container): ContainerConfigurator
    {
        $loader     = new PhpFileLoader($container, new FileLocator(__DIR__));
        $instanceof = [];

        return new ContainerConfigurator($container, $loader, $instanceof, __FILE__, __FILE__);
    }
}

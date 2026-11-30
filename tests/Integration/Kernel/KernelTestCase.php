<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Integration\Kernel;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Filesystem\Filesystem;

use function sys_get_temp_dir;

/**
 * Boots {@see TestKernel} with a configuration and creates the kit's tables. The compiled containers of a previous run
 * are removed once per class, so the extension, the configuration tree and the pass really run (coverage).
 */
abstract class KernelTestCase extends TestCase
{
    protected ?TestKernel $kernel = null;

    public static function setUpBeforeClass(): void
    {
        (new Filesystem())->remove(sys_get_temp_dir() . '/nowo-dns-kit-kernel');
    }

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        $this->kernel = null;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, bool> $features
     * @param 'ddd'|'standard' $host
     */
    protected function boot(array $config = [], array $features = [], string $host = 'standard', bool $schema = true): ContainerInterface
    {
        $this->kernel?->shutdown();
        $this->kernel = new TestKernel($config, $features, $host);
        $this->kernel->boot();
        if ($schema) {
            $manager = $this->container()->get('nowo_dns_kit.entity_manager');
            self::assertInstanceOf(EntityManagerInterface::class, $manager);
            $tool    = new SchemaTool($manager);
            $classes = $manager->getMetadataFactory()->getAllMetadata();
            $tool->dropSchema($classes);
            $tool->createSchema($classes);
        }

        return $this->container();
    }

    /**
     * The test container of the booted kernel.
     *
     * @phpstan-impure
     */
    protected function container(): ContainerInterface
    {
        self::assertNotNull($this->kernel);
        $container = $this->kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);

        return $container;
    }

    /**
     * A service of the booted kernel, typed.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    protected function service(string $id, string $class): object
    {
        $service = $this->container()->get($id);
        self::assertInstanceOf($class, $service);

        return $service;
    }

    /**
     * The kit's DBAL connection.
     */
    protected function connection(): Connection
    {
        return $this->service('nowo_dns_kit.connection', Connection::class);
    }
}

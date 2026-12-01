<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Integration\Kernel;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Nowo\AuditKitBundle\ActionLog\ActionLogRecorderInterface;
use Nowo\DnsKitBundle\NowoDnsKitBundle;
use Nowo\DnsKitBundle\Testing\FakeCloudflareApi;
use Nowo\DnsKitBundle\Tests\Support\FixedSettings;
use Nowo\DnsKitBundle\Tests\Support\GrantChecker;
use Nowo\DnsKitBundle\Tests\Support\Harness;
use Nowo\DnsKitBundle\Tests\Support\RecordingLogger;
use Nowo\DnsKitBundle\Tests\Support\TestDatabase;
use Nowo\InstanceSettingsBundle\Settings\InstanceSettingsInterface;
use Nowo\UiKitBundle\NowoUiKitBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Twig\Extra\TwigExtraBundle\TwigExtraBundle;

use function array_replace_recursive;
use function base64_encode;
use function dirname;
use function getmypid;
use function hash;
use function md5;
use function serialize;
use function sys_get_temp_dir;

/**
 * Kernel of the integration tests: FrameworkBundle, DoctrineBundle, the bundle, SecurityBundle on request. The clock is
 * a MockClock, the logger a {@see RecordingLogger}, the kit's HTTP client a MockHttpClient on the fake Cloudflare API
 * (`test.fake_api`) and its DNS lookup a static public answer ({@see TestOverridesPass}).
 *
 * Host kinds (REQ-ARCH-001): `standard` = default entity manager, attribute mapping, default ports (role checker,
 * single tenant, security actor, sodium box); `ddd` = a second connection and entity manager `dns`, XML mapping, and
 * the host's own gate, checker, settings provider and resolvers.
 */
final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param array<string, mixed> $bundleConfig `nowo_dns_kit` configuration (merged over the defaults)
     * @param array<string, bool> $features security, auditkit, instance_settings, no_debug, ui (Twig + UiKit + forms + routes), no_messenger
     * @param 'ddd'|'standard' $host
     */
    public function __construct(
        private readonly array $bundleConfig = [],
        private readonly array $features = [],
        private readonly string $host = 'standard',
    ) {
        parent::__construct('test', !($features['no_debug'] ?? false));
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new DoctrineBundle();
        if ($this->feature('security') || $this->feature('ui')) {
            yield new SecurityBundle();
        }
        if ($this->feature('ui')) {
            yield new TwigBundle();
            yield new TwigExtraBundle();
            yield new NowoUiKitBundle();
        }
        yield new NowoDnsKitBundle();
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__, 3);
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir() . '/nowo-dns-kit-kernel/' . $this->id() . '/cache';
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir() . '/nowo-dns-kit-kernel/' . $this->id() . '/log';
    }

    protected function build(ContainerBuilder $container): void
    {
        $container->register('test.mock_clock', MockClock::class)->setArguments(['2026-12-01 10:00:00', 'UTC'])->setPublic(true);
        $container->register('logger', RecordingLogger::class)->setPublic(true);
        $container->register('test.fake_api', FakeCloudflareApi::class)->setPublic(true)
            ->addMethodCall('addAccount', [Harness::ACC1, 'Acme'], true);
        $container->register('test.checker', GrantChecker::class)->setPublic(true);
        $container->register('test.settings', FixedSettings::class)->setPublic(true);
        if ($this->feature('auditkit')) {
            $container->register(ActionLogRecorderInterface::class)->setSynthetic(true)->setPublic(true);
        }
        if ($this->feature('instance_settings')) {
            $container->register(InstanceSettingsInterface::class)->setSynthetic(true)->setPublic(true);
        }
        if ($this->feature('ui')) {
            // TwigBundle loads its form services only when symfony/form is a runtime dependency; it is a dev one here.
            (new PhpFileLoader($container, new FileLocator(dirname(__DIR__, 3) . '/vendor/symfony/twig-bundle/Resources/config')))->load('form.php');
        }
        $container->addCompilerPass(new TestOverridesPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -1000);
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'test'                  => true,
            'secret'                => 'dns-kit-test',
            'http_method_override'  => false,
            'handle_all_throwables' => true,
            'php_errors'            => ['log' => true],
            'messenger'             => ['enabled' => !$this->feature('no_messenger')],
            'scheduler'             => ['enabled' => !$this->feature('no_messenger')],
        ] + ($this->feature('ui') ? [
            'form'            => true,
            'property_access' => true,
            'csrf_protection' => true,
            'session'         => ['storage_factory_id' => 'session.storage.factory.mock_file'],
            'translator'      => ['fallbacks' => ['en']],
        ] : []));
        $url = TestDatabase::url();
        $container->extension('doctrine', $this->host === 'ddd'
            ? [
                'dbal' => ['default_connection' => 'default', 'connections' => ['default' => ['url' => $url], 'dns' => ['url' => $url]]],
                'orm'  => ['default_entity_manager' => 'default', 'entity_managers' => ['default' => ['connection' => 'default'], 'dns' => ['connection' => 'dns']]],
            ]
            : ['dbal' => ['url' => $url], 'orm' => ['entity_managers' => ['default' => ['connection' => 'default']]]]);
        if ($this->feature('security') || $this->feature('ui')) {
            $container->extension('security', [
                'providers' => ['memory' => ['memory' => ['users' => [
                    'admin'  => ['password' => 'x', 'roles' => ['ROLE_SUPER']],
                    'viewer' => ['password' => 'x', 'roles' => ['ROLE_VIEWER']],
                ]]]],
                'role_hierarchy' => ['ROLE_SUPER' => ['ROLE_ADMIN', 'ROLE_DNS']],
                'firewalls'      => ['main' => ['lazy' => true, 'provider' => 'memory']],
            ]);
        }
        $defaults = [
            'secrets' => ['keys' => ['k1' => base64_encode(hash('sha256', __FILE__ . '|' . getmypid() . '|' . TestDatabase::url(), true))], 'current_key_id' => 'k1'],
            'audit'   => ['auditkit' => $this->feature('auditkit')],
        ];
        $defaults += $this->host === 'ddd'
            ? [
                'doctrine'          => ['entity_manager' => 'dns', 'mapping' => 'xml', 'table_prefix' => 'host_'],
                'gate'              => 'test.checker',
                'security'          => ['access_checker' => 'test.checker'],
                'settings_provider' => 'test.settings',
            ]
            : ['doctrine' => ['mapping' => 'attribute']];
        $container->extension('nowo_dns_kit', array_replace_recursive($defaults, $this->bundleConfig));
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        if ($this->feature('ui')) {
            $routes->import(dirname(__DIR__, 3) . '/src/Resources/config/routes.php');
        }
    }

    private function feature(string $name): bool
    {
        return $this->features[$name] ?? false;
    }

    private function id(): string
    {
        return md5(serialize([$this->bundleConfig, $this->features, $this->host, TestDatabase::url()]));
    }
}

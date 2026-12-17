<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Unit\Infrastructure\Symfony;

use Nowo\DnsKitBundle\Bridge\Messenger\PurgeDnsConnectionHandler;
use Nowo\DnsKitBundle\Bridge\Messenger\RefreshDnsConnectionHandler;
use Nowo\DnsKitBundle\Bridge\Scheduler\RefreshAllDnsConnectionsHandler;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Controller\DnsKitController;
use Nowo\DnsKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler\TwigPathsPass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Config\Resource\FileExistenceResource;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Twig\Loader\FilesystemLoader;

use function array_filter;
use function array_values;
use function dirname;
use function mkdir;
use function rmdir;
use function str_contains;
use function sys_get_temp_dir;
use function uniqid;

/**
 * REQ-TWIG-001 / REQ-TWIG-002: the canonical `@NowoDnsKitBundle` namespace, application overrides first, the
 * deprecated `@NowoDnsKit` paths mirrored; REQ-MSG-001: the handlers carry `#[AsMessageHandler]`.
 */
final class TwigPathsPassTest extends TestCase
{
    #[Test]
    public function nothingIsRegisteredWithThePagesOffOrWithoutTwig(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('twig.loader.native_filesystem', new Definition(FilesystemLoader::class));
        (new TwigPathsPass())->process($container);
        self::assertSame([], $container->getDefinition('twig.loader.native_filesystem')->getMethodCalls());

        $withoutTwig = new ContainerBuilder();
        $withoutTwig->setDefinition(DnsKitController::class, new Definition(DnsKitController::class));
        (new TwigPathsPass())->process($withoutTwig);
        self::assertFalse($withoutTwig->hasDefinition('twig.loader.native_filesystem'));
    }

    #[Test]
    public function theOverrideDirectoryComesFirstAndLegacyPathsAreMirrored(): void
    {
        $project  = sys_get_temp_dir() . '/dns-kit-twig-' . uniqid();
        $override = $project . '/templates/bundles/NowoDnsKitBundle';
        $legacy   = $project . '/legacy';
        mkdir($override, 0o777, true);
        mkdir($legacy);
        $views = dirname(__DIR__, 4) . '/src/Resources/views';

        try {
            $container = new ContainerBuilder();
            $container->setParameter('kernel.project_dir', $project . '/');
            $container->setParameter('legacy_dir', $legacy);
            $container->setDefinition(DnsKitController::class, new Definition(DnsKitController::class));
            $loader = new Definition(FilesystemLoader::class);
            // What TwigBundle registers for the 0.2.x namespace: a host `twig.paths` entry, a prepended path, the
            // override directory and the bundle views, plus another namespace that must be ignored.
            $loader->addMethodCall('addPath', ['%legacy_dir%', 'NowoDnsKit']);
            $loader->addMethodCall('addPath', [$override, 'NowoDnsKit']);
            $loader->addMethodCall('addPath', [$views, 'NowoDnsKit']);
            $loader->addMethodCall('prependPath', [$project, 'NowoDnsKit']);
            $loader->addMethodCall('addPath', [$project, 'Other']);
            $loader->addMethodCall('addPath', [null, 'NowoDnsKit']);
            $container->setDefinition('twig.loader.native_filesystem', $loader);
            $container->setAlias('twig.loader.native', 'twig.loader.alias');
            $container->setAlias('twig.loader.alias', 'twig.loader.native_filesystem');

            (new TwigPathsPass())->process($container);

            $calls = [];
            foreach ($container->getDefinition('twig.loader.native_filesystem')->getMethodCalls() as $call) {
                self::assertIsArray($call);
                self::assertIsArray($call[1]);
                if (($call[1][1] ?? null) === TwigPathsPass::TWIG_NAMESPACE || ($call[1][1] ?? null) === '!' . TwigPathsPass::TWIG_NAMESPACE) {
                    $calls[] = [$call[0], ...array_values($call[1])];
                }
            }
            self::assertSame([
                ['prependPath', $override, 'NowoDnsKitBundle'],
                ['addPath', $project, 'NowoDnsKitBundle'],
                ['addPath', $legacy, 'NowoDnsKitBundle'],
                ['addPath', $views, 'NowoDnsKitBundle'],
                ['addPath', $views, '!NowoDnsKitBundle'],
            ], $calls);
        } finally {
            rmdir($override);
            rmdir($project . '/templates/bundles');
            rmdir($project . '/templates');
            rmdir($legacy);
            rmdir($project);
        }
    }

    #[Test]
    public function withoutAnOverrideDirectoryTheBundleViewsAreTheOnlyPath(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir() . '/dns-kit-none-' . uniqid());
        $container->setDefinition(DnsKitController::class, new Definition(DnsKitController::class));
        $container->setDefinition('twig.loader.filesystem', new Definition(FilesystemLoader::class));
        (new TwigPathsPass())->process($container);

        $resources = array_filter(
            $container->getResources(),
            static fn (object $resource): bool => $resource instanceof FileExistenceResource && str_contains((string) $resource, '/templates/bundles/NowoDnsKitBundle'),
        );
        self::assertCount(1, $resources);

        $calls = $container->getDefinition('twig.loader.filesystem')->getMethodCalls();
        self::assertCount(2, $calls);
        self::assertSame(['addPath', [dirname(__DIR__, 4) . '/src/Resources/views', 'NowoDnsKitBundle']], $calls[0]);
    }

    #[Test]
    public function theHandlersCarryAsMessageHandler(): void
    {
        foreach ([RefreshDnsConnectionHandler::class, PurgeDnsConnectionHandler::class, RefreshAllDnsConnectionsHandler::class] as $handler) {
            self::assertCount(1, (new ReflectionClass($handler))->getAttributes(AsMessageHandler::class), $handler);
        }
    }
}

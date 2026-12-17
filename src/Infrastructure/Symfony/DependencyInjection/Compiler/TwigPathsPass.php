<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler;

use Nowo\DnsKitBundle\Infrastructure\Symfony\Controller\DnsKitController;
use Symfony\Component\Config\Resource\FileExistenceResource;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

use function dirname;
use function in_array;
use function is_array;
use function is_dir;
use function is_string;
use function rtrim;

/**
 * Registers the canonical Twig namespace `@NowoDnsKitBundle` (REQ-TWIG-002) on the native filesystem loader when the
 * pages are on (`ui.enabled`), so an application file under `templates/bundles/NowoDnsKitBundle/<subpath>` always
 * wins over the copy inside the package (REQ-TWIG-001).
 *
 * The legacy namespace `@NowoDnsKit` (Symfony's default name for this bundle, used up to 0.2.x) stays registered by
 * TwigBundle and is deprecated: it is removed in the next major. Every path a host registered for it (an override
 * directory under a custom `twig.default_path`, a `twig.paths` entry) is mirrored, in the same order, on the
 * canonical namespace, so overrides made for 0.2.x keep applying now that the bundle renders `@NowoDnsKitBundle/...`.
 */
final class TwigPathsPass implements CompilerPassInterface
{
    /**
     * The canonical Twig namespace: bundle class name, translation domain and override directory name.
     */
    public const TWIG_NAMESPACE = 'NowoDnsKitBundle';

    /**
     * The 0.2.x namespace (Symfony's default for the bundle); deprecated, removed in the next major.
     */
    public const LEGACY_TWIG_NAMESPACE = 'NowoDnsKit';

    /**
     * {@inheritDoc}
     */
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(DnsKitController::class)) {
            return;
        }
        $loaderId = $this->nativeLoaderId($container);
        if ($loaderId === null) {
            return;
        }
        $definition = $container->getDefinition($loaderId);
        $views      = dirname(__DIR__, 4) . '/Resources/views';
        $registered = [];

        $projectDir = $container->hasParameter('kernel.project_dir') ? $container->getParameter('kernel.project_dir') : null;
        if (is_string($projectDir)) {
            $override = rtrim($projectDir, '/\\') . '/templates/bundles/' . self::TWIG_NAMESPACE;
            $container->addResource(new FileExistenceResource($override));
            if (is_dir($override)) {
                // @igor-ignore - Container compile-time DI mutation; not runtime worker state.
                $definition->addMethodCall('prependPath', [$override, self::TWIG_NAMESPACE]);
                $registered[] = $override;
            }
        }

        foreach ($this->legacyPaths($container, $definition) as $path) {
            if ($path === $views || in_array($path, $registered, true)) {
                continue;
            }
            // @igor-ignore - Container compile-time DI mutation; not runtime worker state.
            $definition->addMethodCall('addPath', [$path, self::TWIG_NAMESPACE]);
            $registered[] = $path;
        }

        // @igor-ignore - Container compile-time DI mutation; not runtime worker state.
        $definition->addMethodCall('addPath', [$views, self::TWIG_NAMESPACE]);
        // @igor-ignore - Container compile-time DI mutation; not runtime worker state.
        $definition->addMethodCall('addPath', [$views, '!' . self::TWIG_NAMESPACE]);
    }

    /**
     * The paths registered for the legacy namespace, in loader order (prepended ones first).
     *
     * @return list<string>
     */
    private function legacyPaths(ContainerBuilder $container, Definition $definition): array
    {
        $prepended = [];
        $added     = [];
        foreach ($definition->getMethodCalls() as $call) {
            $method    = is_array($call) ? $call[0] ?? null : null;
            $arguments = is_array($call) ? $call[1] ?? null : null;
            if (!is_array($arguments) || ($arguments[1] ?? null) !== self::LEGACY_TWIG_NAMESPACE) {
                continue;
            }
            $path = $container->getParameterBag()->resolveValue($arguments[0] ?? null);
            if (!is_string($path)) {
                continue;
            }
            if ($method === 'prependPath') {
                $prepended = [$path, ...$prepended];
            } elseif ($method === 'addPath') {
                $added[] = $path;
            }
        }

        return [...$prepended, ...$added];
    }

    /**
     * The native filesystem loader definition id, following alias chains.
     */
    private function nativeLoaderId(ContainerBuilder $container): ?string
    {
        foreach (['twig.loader.native', 'twig.loader.native_filesystem', 'twig.loader.filesystem'] as $id) {
            for ($i = 0; $i < 32 && $container->hasAlias($id); ++$i) {
                $id = (string) $container->getAlias($id);
            }
            if ($container->hasDefinition($id)) {
                return $id;
            }
        }

        return null;
    }
}

<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\Routing;

use Nowo\DnsKitBundle\Infrastructure\Symfony\Controller\DnsKitController;
use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

use function rtrim;

/**
 * The routes of the optional pages (type `nowo_dns_kit`, imported by `@NowoDnsKitBundle/Resources/config/routes.php`):
 * `nowo_dns_kit_*` under `ui.path_prefix`, ids restricted to UUIDs, POST only for the actions. With `ui.enabled` off
 * there is no route at all (404).
 */
final class DnsKitRouteLoader extends Loader
{
    /** The loader type. */
    public const TYPE = 'nowo_dns_kit';

    /** UUID requirement of the ids. */
    private const ID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    /**
     * @param bool $enabled `ui.enabled`
     * @param string $prefix `ui.path_prefix`
     */
    public function __construct(private readonly bool $enabled, private readonly string $prefix, ?string $env = null)
    {
        parent::__construct($env);
    }

    /**
     * {@inheritDoc}
     */
    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        $routes = new RouteCollection();
        if (!$this->enabled) {
            return $routes;
        }
        $base = rtrim($this->prefix, '/');
        foreach ([
            'connections'        => ['/', 'connections', ['GET']],
            'connection_new'     => ['/connections/new', 'connectionNew', ['GET', 'POST']],
            'connection_edit'    => ['/connections/{id}/edit', 'connectionEdit', ['GET', 'POST']],
            'connection_token'   => ['/connections/{id}/token', 'connectionToken', ['GET', 'POST']],
            'connection_remove'  => ['/connections/{id}/remove', 'connectionRemove', ['POST']],
            'connection_check'   => ['/connections/{id}/check', 'connectionCheck', ['POST']],
            'connection_refresh' => ['/connections/{id}/refresh', 'connectionRefresh', ['POST']],
            'zones'              => ['/zones', 'zones', ['GET']],
            'zone'               => ['/zones/{id}', 'zone', ['GET']],
        ] as $name => [$path, $action, $methods]) {
            $routes->add('nowo_dns_kit_' . $name, new Route(
                $base . ($path === '/' && $base !== '' ? '' : $path),
                ['_controller' => DnsKitController::class . '::' . $action],
                ['id' => self::ID],
                methods: $methods,
            ));
        }

        return $routes;
    }

    /**
     * {@inheritDoc}
     */
    public function supports(mixed $resource, ?string $type = null): bool
    {
        return $type === self::TYPE;
    }
}

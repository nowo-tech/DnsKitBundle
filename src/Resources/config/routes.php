<?php

declare(strict_types=1);

use Nowo\DnsKitBundle\Infrastructure\Symfony\Routing\DnsKitRouteLoader;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/*
 * The optional pages of the DNS kit (0.2.0): import this file from the host's routing to expose them under
 * `nowo_dns_kit.ui.path_prefix` (`ui.enabled: true`; nothing is routed otherwise).
 *
 *     # config/routes/nowo_dns_kit.yaml
 *     nowo_dns_kit:
 *         resource: '@NowoDnsKitBundle/Resources/config/routes.php'
 */
return static function (RoutingConfigurator $routes): void {
    $routes->import('.', DnsKitRouteLoader::TYPE);
};

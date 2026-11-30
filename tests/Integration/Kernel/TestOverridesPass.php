<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Integration\Kernel;

use Nowo\DnsKitBundle\Infrastructure\Cloudflare\CloudflareClient;
use Nowo\DnsKitBundle\Testing\StaticDnsLookup;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\MockHttpClient;

use function in_array;
use function str_starts_with;

/**
 * Test overrides applied after every extension: the MockClock as `clock`, the kit's HTTP client as a MockHttpClient on
 * the fake Cloudflare API (the only thing a test may swap, contract section 14), the static DNS answer, and every
 * service of the kit public.
 */
final class TestOverridesPass implements CompilerPassInterface
{
    /** Framework services the tests read. */
    private const PUBLIC = ['event_dispatcher', 'security.token_storage', 'translator', 'doctrine.dbal.default_connection'];

    public function process(ContainerBuilder $container): void
    {
        $container->setAlias('clock', 'test.mock_clock')->setPublic(true);
        $container->setDefinition('nowo_dns_kit.http_client', new Definition(MockHttpClient::class, [new Reference('test.fake_api'), CloudflareClient::BASE_URL]));
        $container->setDefinition('nowo_dns_kit.dns_lookup', new Definition(StaticDnsLookup::class));
        foreach ($container->getDefinitions() as $id => $definition) {
            if ($this->exposed($id)) {
                $definition->setPublic(true);
            }
        }
        foreach ($container->getAliases() as $id => $alias) {
            if ($this->exposed($id)) {
                $alias->setPublic(true);
            }
        }
    }

    private function exposed(string $id): bool
    {
        return str_starts_with($id, 'nowo_dns_kit.') || str_starts_with($id, 'Nowo\\DnsKitBundle\\') || in_array($id, self::PUBLIC, true);
    }
}

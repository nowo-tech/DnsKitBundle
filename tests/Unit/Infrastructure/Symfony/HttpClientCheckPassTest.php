<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Unit\Infrastructure\Symfony;

use Nowo\DnsKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler\HttpClientCheckPass;
use Nowo\DnsKitBundle\Infrastructure\Symfony\DependencyInjection\ServiceDefinitions;
use Nowo\DnsKitBundle\NowoDnsKitBundle;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Component\HttpClient\ScopingHttpClient;
use Symfony\Component\HttpClient\TraceableHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function in_array;
use function is_string;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * ZMY-L1 / ZMY-L2 (0.3.2): build-time warnings when `nowo_dns_kit.http_client` is, wraps or is decorated by the
 * framework client, a profiler-traced client or a retrying client; nothing for the kit's own or a plain host client.
 */
final class HttpClientCheckPassTest extends TestCase
{
    #[Test]
    public function theKitsOwnClientAndAPlainHostClientGiveNoWarningUnlessDecoratedWithRetries(): void
    {
        $own = new ContainerBuilder();
        $own->setDefinition(ServiceDefinitions::HTTP_CLIENT, new Definition(HttpClientInterface::class));
        self::assertSame([], $this->warnings($own));

        $own->setDefinition('app.retry_decorator', (new Definition(RetryableHttpClient::class, [new Reference('.inner')]))->setDecoratedService(ServiceDefinitions::HTTP_CLIENT));
        self::assertSame([HttpClientCheckPass::RETRY_WARNING], $this->warnings($own), 'a retrying decorator of the kit\'s own client');

        $host = new ContainerBuilder();
        $host->setDefinition('app.dns_client', new Definition(MockHttpClient::class, [[new Reference('app.missing')], new Definition(NullLogger::class)]));
        $host->setDefinition('app.logger', new Definition(NullLogger::class, [new Reference('app.dns_client')]));
        $host->setDefinition('app.dns_client.logging', (new Definition(MockHttpClient::class, [new Reference('.inner'), new Reference('app.logger')]))->setDecoratedService('app.dns_client'));
        $host->setAlias(ServiceDefinitions::HTTP_CLIENT, 'app.dns_client');
        self::assertSame([], $this->warnings($host));
    }

    #[Test]
    public function theFrameworkClientTracedAndRetriedGivesThreeWarnings(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('http_client.transport', new Definition(HttpClientInterface::class));
        $container->setDefinition('http_client', new Definition(HttpClientInterface::class, [new Reference('http_client.transport')]));
        $container->setDefinition('http_client.retryable', (new Definition(RetryableHttpClient::class, [new Reference('.inner')]))->setDecoratedService('http_client', null, 25));
        $container->setDefinition('.debug.http_client', (new Definition(TraceableHttpClient::class, [new Reference('.inner'), new Reference('debug.stopwatch')]))->setDecoratedService('http_client', null, 100));
        $container->setAlias('app.client', 'http_client');
        $container->setAlias(ServiceDefinitions::HTTP_CLIENT, 'app.client');

        self::assertSame([HttpClientCheckPass::FRAMEWORK_WARNING, HttpClientCheckPass::TRACE_WARNING, HttpClientCheckPass::RETRY_WARNING], $this->warnings($container));
    }

    #[Test]
    public function aScopedClientWrappingARetryingClientInAnInlineDefinitionIsFound(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('app.retry', new Definition(RetryableHttpClient::class, [new Reference('app.scoped')]));
        $container->setDefinition('app.scoped', (new Definition(ScopingHttpClient::class, [['inner' => new Definition(MockHttpClient::class, [new Reference('app.retry')])]]))->setFactory([ScopingHttpClient::class, 'forBaseUri']));
        $container->setDefinition('app.child', new ChildDefinition('app.scoped'));
        $container->setAlias(ServiceDefinitions::HTTP_CLIENT, 'app.child');
        $container->setDefinition('app.child.extra', (new Definition(MockHttpClient::class, [new Reference('app.scoped')]))->setDecoratedService('app.child'));

        self::assertSame([HttpClientCheckPass::RETRY_WARNING], $this->warnings($container));
    }

    #[Test]
    public function aLongChainIsFollowedOnlyUpToTheCap(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('app.client.70', new Definition(RetryableHttpClient::class));
        for ($i = 0; $i < 70; ++$i) {
            $container->setAlias('app.client.' . $i, 'app.client.' . ($i + 1));
        }
        $container->setAlias(ServiceDefinitions::HTTP_CLIENT, 'app.client.0');

        self::assertSame([], $this->warnings($container));
    }

    #[Test]
    public function theBundleRegistersThePassLateBeforeOptimisation(): void
    {
        $container = new ContainerBuilder();
        (new NowoDnsKitBundle())->build($container);
        $found = false;
        foreach ($container->getCompilerPassConfig()->getBeforeOptimizationPasses() as $pass) {
            $found = $found || $pass instanceof HttpClientCheckPass;
        }
        self::assertTrue($found);
    }

    /**
     * The pass's messages in the compiler log.
     *
     * @return list<string>
     */
    private function warnings(ContainerBuilder $container): array
    {
        (new HttpClientCheckPass())->process($container);
        $prefix = HttpClientCheckPass::class . ': ';
        $out    = [];
        foreach ($container->getCompiler()->getLog() as $line) {
            if (is_string($line) && str_starts_with($line, $prefix) && !in_array(substr($line, strlen($prefix)), $out, true)) {
                $out[] = substr($line, strlen($prefix));
            }
        }

        return $out;
    }
}

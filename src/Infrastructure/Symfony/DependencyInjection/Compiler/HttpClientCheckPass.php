<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler;

use Nowo\DnsKitBundle\Infrastructure\Symfony\DependencyInjection\ServiceDefinitions;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Component\HttpClient\TraceableHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function count;
use function is_a;
use function is_array;
use function is_string;

/**
 * Build-time warnings for a host HTTP client that would weaken the Cloudflare calls (0.3.2, ZMY-L1 / ZMY-L2). It runs
 * late before optimisation (after the framework's profiler pass registered its tracing decorators, before the
 * decorators are applied and the aliases flattened) and follows `nowo_dns_kit.http_client` through aliases, the
 * decorators registered for each service and the services each one references. It warns, in the container's compiler
 * log, when the chain:
 *
 * - is or wraps the framework client `http_client` (the profiler traces it in debug, the host's logging decorators wrap it);
 * - holds a `TraceableHttpClient` (the profiler keeps every request's options, the `Authorization: Bearer` header
 *   with the API token included);
 * - holds a `RetryableHttpClient` (`retry_failed`: it repeats a `POST` on 429 / 5xx, so a zone or a record can be
 *   created twice; the kit already retries what is safe to retry).
 *
 * The kit's own client (the default) is never traced and never retried, so nothing is logged for it unless a host
 * decorator of it is one of those. The check changes no service and never fails the build: the option is the host's
 * choice.
 */
final class HttpClientCheckPass implements CompilerPassInterface
{
    /** The framework's default client id. */
    public const FRAMEWORK_CLIENT = 'http_client';

    /** Warning: the chain is the framework client. */
    public const FRAMEWORK_WARNING = 'nowo_dns_kit: providers.cloudflare.http_client uses the framework client "http_client". The profiler traces it in debug and logging decorators wrap it, and both can store the Cloudflare API token (Authorization header). Keep the kit\'s own client, or decorate "nowo_dns_kit.http_client" with a decorator that redacts that header (docs/CONFIGURATION.md, HTTP client).';

    /** Warning: the chain holds a traced client. */
    public const TRACE_WARNING = 'nowo_dns_kit: the Cloudflare HTTP client is traced by the profiler (TraceableHttpClient), which stores the request headers, the Cloudflare API token included. Use a client the profiler does not trace (docs/CONFIGURATION.md, HTTP client).';

    /** Warning: the chain holds a retrying client. */
    public const RETRY_WARNING = 'nowo_dns_kit: the Cloudflare HTTP client retries failed requests (RetryableHttpClient, retry_failed). It repeats POST requests too, so a zone or a record can be created twice; the kit retries by itself. Remove retry_failed from that client (docs/CONFIGURATION.md, HTTP client).';

    /** Most services followed from the kit's client (aliases, decorators and wrapped clients). */
    private const MAX_STEPS = 64;

    /**
     * {@inheritDoc}
     */
    public function process(ContainerBuilder $container): void
    {
        /** @var array<string, list<string>> $decorators */
        $decorators = [];
        foreach ($container->getDefinitions() as $id => $definition) {
            $decorated = $definition->getDecoratedService()[0] ?? null;
            if (is_string($decorated)) {
                $decorators[$decorated][] = (string) $id;
            }
        }
        $found = ['trace' => false, 'retry' => false];
        $seen  = [];
        $this->walk($container, ServiceDefinitions::HTTP_CLIENT, $decorators, $found, $seen);
        if (isset($seen[self::FRAMEWORK_CLIENT])) {
            $container->log($this, self::FRAMEWORK_WARNING);
        }
        if ($found['trace']) {
            $container->log($this, self::TRACE_WARNING);
        }
        if ($found['retry']) {
            $container->log($this, self::RETRY_WARNING);
        }
    }

    /**
     * Follows one service id: the decorators registered for it, its definition's class and every service its
     * arguments reference.
     *
     * @param array<string, list<string>> $decorators
     * @param array{trace: bool, retry: bool} $found
     * @param array<string, true> $seen
     */
    private function walk(ContainerBuilder $container, string $id, array $decorators, array &$found, array &$seen): void
    {
        if (isset($seen[$id]) || count($seen) >= self::MAX_STEPS) {
            return;
        }
        $seen[$id] = true;
        foreach ($decorators[$id] ?? [] as $decorator) {
            $this->walk($container, $decorator, $decorators, $found, $seen);
        }
        if ($container->hasAlias($id)) {
            $this->walk($container, (string) $container->getAlias($id), $decorators, $found, $seen);
        } elseif ($container->hasDefinition($id)) {
            $this->definition($container, $container->getDefinition($id), $decorators, $found, $seen);
        }
    }

    /**
     * Notes the class of one definition and follows its arguments. A definition of a class that is not an HTTP
     * client (a logger, a stopwatch) ends the path.
     *
     * @param array<string, list<string>> $decorators
     * @param array{trace: bool, retry: bool} $found
     * @param array<string, true> $seen
     */
    private function definition(ContainerBuilder $container, Definition $definition, array $decorators, array &$found, array &$seen): void
    {
        $class = $definition->getClass();
        if (is_string($class)) {
            if (!is_a($class, HttpClientInterface::class, true)) {
                return;
            }
            $found['trace'] = $found['trace'] || is_a($class, TraceableHttpClient::class, true);
            $found['retry'] = $found['retry'] || is_a($class, RetryableHttpClient::class, true);
        }
        $this->values($container, $definition->getArguments(), $decorators, $found, $seen);
    }

    /**
     * Follows the references and inline definitions in a list of arguments.
     *
     * @param array<array-key, mixed> $values
     * @param array<string, list<string>> $decorators
     * @param array{trace: bool, retry: bool} $found
     * @param array<string, true> $seen
     */
    private function values(ContainerBuilder $container, array $values, array $decorators, array &$found, array &$seen): void
    {
        foreach ($values as $value) {
            if ($value instanceof Reference) {
                $this->walk($container, (string) $value, $decorators, $found, $seen);
            } elseif ($value instanceof Definition) {
                $this->definition($container, $value, $decorators, $found, $seen);
            } elseif (is_array($value)) {
                $this->values($container, $value, $decorators, $found, $seen);
            }
        }
    }
}

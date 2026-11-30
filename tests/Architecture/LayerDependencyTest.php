<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Architecture;

use Nowo\DnsKitBundle\Domain\Value\DnsApiToken;
use Nowo\DnsKitBundle\Domain\Value\SealedSecret;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionUnionType;
use SplFileInfo;

use function class_exists;
use function dirname;
use function file_get_contents;
use function in_array;
use function interface_exists;
use function is_string;
use function preg_match;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * Architecture rules of contract sections 4 and 12 that Deptrac does not express: no entity manager writes in src/,
 * only the Cloudflare adapter (and the test kit's fake) talks HTTP, never a global-key header, and no host-facing
 * public method or property returns the token or the sealed value.
 */
final class LayerDependencyTest extends TestCase
{
    /** Classes allowed to hand out an opened token or a sealed value (internal flow, never host-facing views). */
    private const TOKEN_HOLDERS = [
        'Nowo\DnsKitBundle\Domain\Port\DnsSecretBoxInterface',
        'Nowo\DnsKitBundle\Infrastructure\Secret\SodiumDnsSecretBox',
        'Nowo\DnsKitBundle\Bridge\DoctrineEncrypt\DoctrineEncryptDnsSecretBox',
        'Nowo\DnsKitBundle\Application\ConnectionAccess',
        'Nowo\DnsKitBundle\Infrastructure\Symfony\Command\CommandSupport',
        'Nowo\DnsKitBundle\Domain\Model\ConnectionRecord',
        'Nowo\DnsKitBundle\Domain\Value\SealedSecret',
        'Nowo\DnsKitBundle\Testing\DnsProviderContractTestCase',
    ];

    #[Test]
    public function srcNeverWritesThroughAnEntityManager(): void
    {
        foreach ($this->sources() as $path => $code) {
            self::assertSame(0, preg_match('/->(persist|flush|clear|resetManager)\(/', $code), $path);
        }
    }

    #[Test]
    public function onlyTheCloudflareAdapterTalksHttp(): void
    {
        foreach ($this->sources() as $path => $code) {
            if (str_contains($code, 'HttpClientInterface') || str_contains($code, 'HttpClient\\')) {
                self::assertTrue(str_starts_with($path, 'Infrastructure/Cloudflare/') || str_starts_with($path, 'Testing/') || str_starts_with($path, 'Infrastructure/Symfony/DependencyInjection/'), $path);
            }
            self::assertStringNotContainsStringIgnoringCase('X-Auth-Key', $code, $path);
            self::assertStringNotContainsStringIgnoringCase('X-Auth-Email', $code, $path);
        }
    }

    #[Test]
    public function noHostFacingApiReturnsTheToken(): void
    {
        foreach ($this->sources() as $path => $code) {
            $class = 'Nowo\\DnsKitBundle\\' . str_replace(['/', '.php'], ['\\', ''], $path);
            if ((!class_exists($class) && !interface_exists($class)) || in_array($class, self::TOKEN_HOLDERS, true)) {
                continue;
            }
            $reflection = new ReflectionClass($class);
            foreach ($reflection->getMethods() as $method) {
                if ($method->isPublic() && $method->getDeclaringClass()->getName() === $class && $method->getName() !== '__construct') {
                    foreach ($this->types($method->getReturnType()) as $type) {
                        self::assertNotContains($type, [DnsApiToken::class, SealedSecret::class], $class . '::' . $method->getName());
                    }
                }
            }
            foreach ($reflection->getProperties() as $property) {
                if ($property->isPublic()) {
                    foreach ($this->types($property->getType()) as $type) {
                        self::assertNotContains($type, [DnsApiToken::class, SealedSecret::class], $class . '::$' . $property->getName());
                    }
                }
            }
        }
    }

    /**
     * @return list<string>
     */
    private function types(mixed $type): array
    {
        if ($type instanceof ReflectionNamedType) {
            return [$type->getName()];
        }
        $names = [];
        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $inner) {
                $names = [...$names, ...$this->types($inner)];
            }
        }

        return $names;
    }

    /**
     * @return array<string, string> path relative to src/ => code
     */
    private function sources(): array
    {
        $root  = dirname(__DIR__, 2) . '/src/';
        $files = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
            $code = $file->isFile() && $file->getExtension() === 'php' ? file_get_contents($file->getPathname()) : false;
            if (is_string($code)) {
                $files[substr($file->getPathname(), strlen($root))] = $code;
            }
        }

        return $files;
    }
}

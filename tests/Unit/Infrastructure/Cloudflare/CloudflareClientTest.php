<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Unit\Infrastructure\Cloudflare;

use Nowo\DnsKitBundle\Domain\Exception\DnsAlreadyExistsException;
use Nowo\DnsKitBundle\Domain\Exception\DnsAuthenticationException;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;
use Nowo\DnsKitBundle\Domain\Exception\DnsProviderResponseException;
use Nowo\DnsKitBundle\Domain\Exception\DnsProviderUnavailableException;
use Nowo\DnsKitBundle\Domain\Exception\DnsRateLimitedException;
use Nowo\DnsKitBundle\Domain\Exception\DnsScopeMissingException;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use Nowo\DnsKitBundle\Domain\Settings\DnsKitSettings;
use Nowo\DnsKitBundle\Domain\Value\DnsApiToken;
use Nowo\DnsKitBundle\Infrastructure\Cloudflare\Backoff;
use Nowo\DnsKitBundle\Infrastructure\Cloudflare\CloudflareClient;
use Nowo\DnsKitBundle\Infrastructure\Cloudflare\CloudflareErrorMapper;
use Nowo\DnsKitBundle\Testing\StaticDnsLookup;
use Nowo\DnsKitBundle\Tests\Support\FixedSettings;
use Nowo\OutboundUrlGuardBundle\Guard\OutboundUrlGuard;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

use function json_encode;
use function str_repeat;

/**
 * The HTTP edge (contract section 14): options, caps, decoding, error mapping, retries in the console only.
 */
final class CloudflareClientTest extends TestCase
{
    private DnsApiToken $token;

    protected function setUp(): void
    {
        $this->token = new DnsApiToken('unit_token_0123456789abcdef');
    }

    #[Test]
    public function aCallSendsTheBoundedOptionsToTheConstantHost(): void
    {
        /** @var array{0: string, 1: string, 2: array<string, mixed>} $seen */
        $seen   = ['', '', []];
        $client = $this->client([static function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen = [$method, $url, $options];

            return self::ok(['id' => 'x'], ['page' => 1, 'total_pages' => 1]);
        }]);
        $answer = $client->call($this->token, 'POST', 'zones', ['a' => 'b c'], ['name' => 'example.com']);
        self::assertSame(['id' => 'x'], $answer->result);
        self::assertSame(['page' => 1, 'total_pages' => 1], $answer->info);
        self::assertSame(['POST', 'https://api.cloudflare.com/client/v4/zones?a=b%20c'], [$seen[0], $seen[1]]);
        self::assertSame(0, $seen[2]['max_redirects']);
        self::assertSame(10.0, $seen[2]['timeout']);
        self::assertSame(20.0, $seen[2]['max_duration']);
        self::assertIsArray($seen[2]['headers']);
        self::assertContains('User-Agent: nowo-dns-kit/0.1', $seen[2]['headers']);
        self::assertSame('{"name":"example.com"}', $seen[2]['body']);
        self::assertSame(['api.cloudflare.com' => '104.16.132.229', 'api.cloudflare.com.' => '104.16.132.229'], $seen[2]['resolve']);
    }

    #[Test]
    public function refusalsAreMappedByStatusAndCodeOnly(): void
    {
        $cases = [
            [new MockResponse('', ['http_code' => 301]), DnsProviderUnavailableException::class],
            [new MockResponse('{"success":false,"errors":[{"code":10000,"message":"leak me"}]}', ['http_code' => 401]), DnsAuthenticationException::class],
            [new MockResponse('{"success":false,"errors":[{"code":9109}]}', ['http_code' => 403]), DnsScopeMissingException::class],
            [new MockResponse('{"success":false,"errors":[{"code":7003}]}', ['http_code' => 400]), DnsNotFoundException::class],
            [new MockResponse('{"success":false,"errors":[{"code":81058}]}', ['http_code' => 400]), DnsAlreadyExistsException::class],
            [new MockResponse('{"success":false,"errors":[{"code":1061}]}', ['http_code' => 400]), DnsAlreadyExistsException::class],
            [new MockResponse('{"success":false,"errors":[{"code":9106}]}', ['http_code' => 400]), DnsAuthenticationException::class],
            [new MockResponse('{"success":false,"errors":[{"code":9005},"junk"]}', ['http_code' => 400]), DnsValidationException::class],
            [new MockResponse('{"success":false,"errors":[{"code":1234}]}', ['http_code' => 200]), DnsProviderResponseException::class],
            [new MockResponse('{"success":false,"errors":"no"}', ['http_code' => 418]), DnsProviderResponseException::class],
            [new MockResponse('[1,2', ['http_code' => 200]), DnsProviderResponseException::class],
            [new MockResponse('"text"', ['http_code' => 200]), DnsProviderResponseException::class],
            [new MockResponse('"text"', ['http_code' => 404]), DnsNotFoundException::class],
            [new MockResponse('<html>', ['http_code' => 503]), DnsProviderUnavailableException::class],
            [new MockResponse('', ['error' => 'connection refused']), DnsProviderUnavailableException::class],
            [new MockResponse(str_repeat('x', 70000), ['http_code' => 200]), DnsProviderResponseException::class],
        ];
        foreach ($cases as [$response, $class]) {
            try {
                $this->client([$response], new DnsKitSettings(maxResponseBytes: 65536))->call($this->token, 'GET', 'zones');
                self::fail($class);
            } catch (DnsKitException $e) {
                self::assertInstanceOf($class, $e);
                self::assertStringNotContainsString('leak me', $e->getMessage());
            }
        }
        self::assertSame([9109], (new DnsScopeMissingException(null, [9109]))->providerCodes);
        self::assertInstanceOf(DnsRateLimitedException::class, CloudflareErrorMapper::map(429, []));
    }

    #[Test]
    public function aWebRequestNeverWaits(): void
    {
        $client = $this->client([new MockResponse('{}', ['http_code' => 429, 'response_headers' => ['retry-after: 2']])], null, new Backoff(false, new MockClock()));
        try {
            $client->call($this->token, 'GET', 'zones');
            self::fail('429');
        } catch (DnsRateLimitedException $e) {
            self::assertSame(2, $e->retryAfterSeconds);
        }
    }

    #[Test]
    public function theConsoleRetriesTransientFailuresAndShortRateLimits(): void
    {
        $clock     = new MockClock('2026-12-01 10:00:00');
        $responses = [
            new MockResponse('', ['http_code' => 502]),
            new MockResponse('', ['error' => 'timeout']),
            self::ok(['done' => true]),
        ];
        $client = $this->client($responses, null, new Backoff(true, $clock));
        self::assertSame(['done' => true], $client->call($this->token, 'GET', 'zones')->result);
        self::assertSame('2026-12-01 10:00:10', $clock->now()->format('Y-m-d H:i:s'), 'waited 2 s then 8 s');

        $client = $this->client([new MockResponse('{}', ['http_code' => 429, 'response_headers' => ['retry-after: 5']]), new MockResponse('{}', ['http_code' => 429]), self::ok(1)], null, new Backoff(true, $clock));
        self::assertSame(1, $client->call($this->token, 'GET', 'zones')->result);

        // A Retry-After longer than allowed fails at once; retries are bounded; a guard or redirect failure is never retried.
        foreach ([
            [[new MockResponse('{}', ['http_code' => 429, 'response_headers' => ['retry-after: 600']])], DnsRateLimitedException::class],
            [[new MockResponse('', ['http_code' => 500]), new MockResponse('', ['http_code' => 500]), new MockResponse('', ['http_code' => 500])], DnsProviderUnavailableException::class],
            [[new MockResponse('', ['http_code' => 307])], DnsProviderUnavailableException::class],
        ] as [$answers, $class]) {
            try {
                $this->client($answers, null, new Backoff(true, $clock))->call($this->token, 'GET', 'zones');
                self::fail($class);
            } catch (DnsKitException $e) {
                self::assertInstanceOf($class, $e);
            }
        }
        self::assertTrue((new Backoff())->canWait(), 'PHPUnit runs in the cli SAPI');
    }

    #[Test]
    public function theKillSwitchAndTheGuardStopTheCallBeforeAnyRequest(): void
    {
        $requests = 0;
        $factory  = static function () use (&$requests): MockResponse {
            ++$requests;

            return self::ok(null);
        };
        try {
            $this->client([$factory], new DnsKitSettings(outboundEnabled: false))->call($this->token, 'GET', 'zones');
            self::fail('disabled');
        } catch (DnsProviderUnavailableException $e) {
            self::assertSame(DnsProviderUnavailableException::OUTBOUND_DISABLED, $e->reason);
        }
        foreach (['127.0.0.1', '10.1.2.3', '169.254.169.254', '::1'] as $ip) {
            try {
                (new CloudflareClient(new MockHttpClient([$factory]), new OutboundUrlGuard(false, true, new StaticDnsLookup($ip)), new FixedSettings(), new Backoff(false, new MockClock())))->call($this->token, 'GET', 'zones');
                self::fail('guard ' . $ip);
            } catch (DnsProviderUnavailableException $e) {
                self::assertSame(DnsProviderUnavailableException::GUARD_REFUSED, $e->reason);
            }
        }
        self::assertSame(0, $requests);
    }

    /**
     * @param list<callable|MockResponse> $responses
     */
    private function client(array $responses, ?DnsKitSettings $settings = null, ?Backoff $backoff = null): CloudflareClient
    {
        return new CloudflareClient(new MockHttpClient($responses), new OutboundUrlGuard(false, true, new StaticDnsLookup()), new FixedSettings($settings ?? new DnsKitSettings()), $backoff ?? new Backoff(false, new MockClock()));
    }

    /**
     * @param array<string, int> $info
     */
    private static function ok(mixed $result, array $info = []): MockResponse
    {
        $body = ['success' => true, 'errors' => [], 'result' => $result];
        if ($info !== []) {
            $body['result_info'] = $info;
        }

        return new MockResponse((string) json_encode($body), ['http_code' => 200]);
    }
}

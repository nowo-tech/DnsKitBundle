<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Unit\Testing;

use Nowo\DnsKitBundle\Testing\FakeCloudflareApi;
use Nowo\DnsKitBundle\Tests\Support\Dig;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;

use function json_decode;

/**
 * The fake Cloudflare API's own answers (the paths the adapter tests do not reach).
 */
final class TestingKitTest extends TestCase
{
    private const ACC = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1';

    #[Test]
    public function theFakeAnswersLikeTheAssumedApi(): void
    {
        $api = (new FakeCloudflareApi())->addAccount(self::ACC, 'Acme')
            ->addToken('reader_token_0123456789abcdef', [self::ACC], ['account_read'])
            ->addToken('owned_token_0123456789abcdefg', [self::ACC], FakeCloudflareApi::ALL_SCOPES, 'active', self::ACC);
        $api->addZone(self::ACC, 'example.com');
        $http = new MockHttpClient($api);
        $call = static fn (string $method, string $url, string $token, ?array $json = null): array => [
            ($r = $http->request($method, $url, ['headers' => ['Authorization' => 'Bearer ' . $token]] + ($json !== null ? ['json' => $json] : [])))->getStatusCode(),
            json_decode($r->getContent(false), true),
        ];
        self::assertSame(404, $call('GET', 'https://api.cloudflare.com/other/path', 'reader_token_0123456789abcdef')[0]);
        self::assertSame(404, $call('GET', 'https://api.cloudflare.com/client/v4/unknown', 'reader_token_0123456789abcdef')[0]);
        self::assertSame(401, $call('GET', 'https://api.cloudflare.com/client/v4/zones', 'nobody_token_0123456789abcdef')[0]);
        self::assertSame(403, $call('GET', 'https://api.cloudflare.com/client/v4/zones', 'reader_token_0123456789abcdef')[0]);
        self::assertSame(403, $call('POST', 'https://api.cloudflare.com/client/v4/zones', 'reader_token_0123456789abcdef', ['name' => 'x.example', 'account' => ['id' => 'ffffffffffffffffffffffffffffffff']])[0]);
        self::assertSame(403, $call('POST', 'https://api.cloudflare.com/client/v4/zones', 'reader_token_0123456789abcdef', ['name' => 'x.example', 'account' => ['id' => self::ACC]])[0]);
        self::assertSame(404, $call('GET', 'https://api.cloudflare.com/client/v4/accounts/ffffffffffffffffffffffffffffffff/registrar/domains', 'owned_token_0123456789abcdefg')[0]);
        self::assertSame(404, $call('GET', 'https://api.cloudflare.com/client/v4/accounts/' . self::ACC . '/registrar/domains/none.example', 'owned_token_0123456789abcdefg')[0]);
        self::assertSame(200, $call('GET', 'https://api.cloudflare.com/client/v4/accounts/' . self::ACC . '/registrar/domains', 'owned_token_0123456789abcdefg')[0]);
        self::assertSame(401, $call('GET', 'https://api.cloudflare.com/client/v4/accounts/' . self::ACC . '/tokens/verify', 'reader_token_0123456789abcdef')[0]);
        self::assertSame('active', Dig::in($call('GET', 'https://api.cloudflare.com/client/v4/accounts/' . self::ACC . '/tokens/verify', 'owned_token_0123456789abcdefg')[1], 'result', 'status'));
        self::assertSame(404, $call('GET', 'https://api.cloudflare.com/client/v4/zones/0123456789abcdef0123456789abcdef/dns_records/x', 'owned_token_0123456789abcdefg')[0]);
        self::assertSame(50, Dig::in($call('GET', 'https://api.cloudflare.com/client/v4/zones?per_page=500&page=0', 'owned_token_0123456789abcdefg')[1], 'result_info', 'per_page'));
        self::assertSame(1, Dig::in($call('GET', 'https://api.cloudflare.com/client/v4/zones', 'owned_token_0123456789abcdefg')[1], 'result_info', 'total_count'));
        self::assertCount(14, $api->requests);
        self::assertSame([], $api->records('0123456789abcdef0123456789abcdef'));
        $api->acceptAnyToken([self::ACC], ['zone_read']);
        self::assertSame(200, $call('GET', 'https://api.cloudflare.com/client/v4/zones', 'any_generated_token_0123456789')[0]);
    }
}

<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Unit\Infrastructure\Cloudflare;

use Nowo\DnsKitBundle\Domain\Port\DnsProviderInterface;
use Nowo\DnsKitBundle\Domain\Value\DnsApiToken;
use Nowo\DnsKitBundle\Domain\Value\ProviderAccountId;
use Nowo\DnsKitBundle\Infrastructure\Cloudflare\Backoff;
use Nowo\DnsKitBundle\Infrastructure\Cloudflare\CloudflareClient;
use Nowo\DnsKitBundle\Infrastructure\Cloudflare\CloudflareDnsProvider;
use Nowo\DnsKitBundle\Testing\DnsProviderContractTestCase;
use Nowo\DnsKitBundle\Testing\FakeCloudflareApi;
use Nowo\DnsKitBundle\Testing\StaticDnsLookup;
use Nowo\DnsKitBundle\Tests\Support\FixedSettings;
use Nowo\OutboundUrlGuardBundle\Guard\OutboundUrlGuard;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;

/**
 * The Cloudflare adapter passes the provider conformance suite (contract section 7.1) against the fake API.
 */
final class CloudflareContractTest extends DnsProviderContractTestCase
{
    private const ACCOUNT = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1';

    private const TOKEN = 'contract_token_0123456789abcdef';

    protected function createProvider(): DnsProviderInterface
    {
        $api   = (new FakeCloudflareApi())->addAccount(self::ACCOUNT, 'Acme')->addToken(self::TOKEN, [self::ACCOUNT]);
        $clock = new MockClock();

        return new CloudflareDnsProvider(new CloudflareClient(new MockHttpClient($api), new OutboundUrlGuard(false, true, new StaticDnsLookup()), new FixedSettings(), new Backoff(false, $clock)), $clock);
    }

    protected function validToken(): DnsApiToken
    {
        return new DnsApiToken(self::TOKEN);
    }

    protected function invalidToken(): DnsApiToken
    {
        return new DnsApiToken('refused_token_0123456789abcdef');
    }

    protected function account(): ProviderAccountId
    {
        return new ProviderAccountId(self::ACCOUNT);
    }
}

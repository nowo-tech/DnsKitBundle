<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Integration\Database;

use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;
use Nowo\DnsKitBundle\Domain\Exception\DnsProviderUnavailableException;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Infrastructure\Cloudflare\CloudflareClient;
use Nowo\DnsKitBundle\Tests\Support\Harness;
use Nowo\DnsKitBundle\Tests\Support\TestDatabase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

use function count;
use function json_encode;
use function str_starts_with;

/**
 * SSRF (contract section 14): the only host is the constant `api.cloudflare.com`; OutboundUrlGuard refuses private,
 * loopback and metadata answers before any request; a redirect is a failure and is never followed; malformed ids are
 * refused before any request; URLs in a response body are ignored.
 */
final class SsrfTest extends TestCase
{
    #[Test]
    public function privateLoopbackAndMetadataAnswersAreRefusedBeforeAnyRequest(): void
    {
        foreach (['10.0.0.1', '127.0.0.1', '169.254.169.254', '192.168.1.10'] as $answer) {
            [$connection] = TestDatabase::fresh();
            $h            = new Harness($connection, null, null, $answer);
            try {
                $h->connections->check(Harness::ctx(), $h->token());
                self::fail('guard');
            } catch (DnsProviderUnavailableException $e) {
                self::assertSame(DnsProviderUnavailableException::GUARD_REFUSED, $e->reason);
            }
            self::assertSame([], $h->api->requests, 'no request left the kit');
            $connection->close();
        }
    }

    #[Test]
    public function redirectsAreNeverFollowedAndBodyUrlsAreIgnored(): void
    {
        $h    = Harness::fresh();
        $conn = new ConnectionId($h->connect());
        $h->api->queue(new MockResponse('', ['http_code' => 302, 'response_headers' => ['location: http://169.254.169.254/latest/meta-data/']]));
        try {
            $h->zones->listLive(Harness::ctx(), $conn);
            self::fail('redirect');
        } catch (DnsProviderUnavailableException $e) {
            self::assertSame([DnsProviderUnavailableException::REDIRECT, 302], [$e->reason, $e->status]);
        }
        $before = count($h->api->requests);

        // A page whose body points elsewhere: only the integers page / total_pages are used.
        $h->api->queue(new MockResponse((string) json_encode(['success' => true, 'errors' => [], 'result' => [], 'result_info' => ['page' => 1, 'total_pages' => 2, 'next' => 'http://169.254.169.254/', 'cursor' => '../../admin']]), ['http_code' => 200]));
        $page = $h->zones->listLive(Harness::ctx(), $conn);
        self::assertSame('2', $page->nextCursor);
        $h->zones->listLive(Harness::ctx(), $conn, $page->nextCursor);
        foreach ($h->api->requests as $request) {
            self::assertTrue(str_starts_with($request['url'], CloudflareClient::BASE_URL), $request['url']);
        }
        self::assertCount($before + 2, $h->api->requests);
        try {
            $h->zones->listLive(Harness::ctx(), $conn, '../../admin');
            self::fail('cursor');
        } catch (DnsValidationException $e) {
            self::assertSame('cursor_invalid', $e->reason);
        }
        $h->connection->close();
    }

    #[Test]
    public function malformedIdsAreRefusedBeforeAnyRequest(): void
    {
        $h    = Harness::fresh();
        $conn = new ConnectionId($h->connect());
        foreach (['../zones', 'abc%2F..', 'abc?x=1', 'abc#x', '/abs'] as $bad) {
            try {
                new ProviderZoneId($bad);
                self::fail('id: ' . $bad);
            } catch (DnsNotFoundException) {
            }
        }
        $before = count($h->api->requests);
        try {
            // Valid for the domain VO, not a Cloudflare id: the adapter refuses it without a request.
            $h->zones->details(Harness::ctx(), $conn, new ProviderZoneId('ZONE_not-hex'));
            self::fail('adapter shape');
        } catch (DnsNotFoundException) {
        }
        self::assertCount($before, $h->api->requests);
        $h->connection->close();
    }
}

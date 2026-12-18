<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Support;

use RuntimeException;
use Symfony\Component\HttpClient\Response\MockResponse;

use function file_get_contents;
use function is_string;

/**
 * Realistic Cloudflare API v4 answers (0.3.1) under `tests/Fixtures/Cloudflare`: shapes from the Cloudflare OpenAPI
 * schema (github.com/cloudflare/api-schemas) and the API docs, with documentation ids and example names only (no real
 * account data).
 */
final class CloudflareFixtures
{
    /** The account of every fixture zone. */
    public const ACCOUNT = '01a7362d577a6c3019a474fd6f485823';

    /** example.com (every documented field, records of every type). */
    public const ZONE_A = '023e105f4ecef8ad9ca31a8372d0c353';

    /** example.net (pending, paused, partial; two record pages). */
    public const ZONE_B = '9a7806061c88ada191ed06f989cc3dac';

    /** example.org (moved, registered at Cloudflare). */
    public const ZONE_C = '5c4b0e0dd3f0a46c06fa8d1c1d5bb3b9';

    /**
     * The fixture `<name>.json` as an answer with the given HTTP status.
     */
    public static function response(string $name, int $status = 200): MockResponse
    {
        $body = file_get_contents(__DIR__ . '/../Fixtures/Cloudflare/' . $name . '.json');
        if (!is_string($body)) {
            throw new RuntimeException('Missing fixture ' . $name);
        }

        return new MockResponse($body, ['http_code' => $status, 'response_headers' => ['content-type: application/json']]);
    }
}

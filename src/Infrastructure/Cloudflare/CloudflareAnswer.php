<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Cloudflare;

/**
 * A successful Cloudflare envelope: its `result` and `result_info` (only the integers `page` and `total_pages` are
 * ever used from it).
 *
 * @internal
 */
final readonly class CloudflareAnswer
{
    /**
     * @param array<array-key, mixed> $info
     */
    public function __construct(public mixed $result, public array $info, public int $status = 200)
    {
    }
}

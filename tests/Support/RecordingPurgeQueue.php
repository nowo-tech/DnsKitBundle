<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Support;

use Nowo\DnsKitBundle\Domain\Port\DnsConnectionPurgeQueueInterface;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

/**
 * A connection purge queue that records what was sent.
 */
final class RecordingPurgeQueue implements DnsConnectionPurgeQueueInterface
{
    /** @var list<array{0: string, 1: string}> tenant, connection */
    public array $sent = [];

    public function enqueue(TenantRef $tenant, ConnectionId $connection): void
    {
        $this->sent[] = [$tenant->value, $connection->value];
    }
}

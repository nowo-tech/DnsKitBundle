<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Support;

use Nowo\DnsKitBundle\Domain\Enum\RefreshReason;
use Nowo\DnsKitBundle\Domain\Port\DnsRefreshQueueInterface;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use RuntimeException;

/**
 * A refresh queue that records what was sent.
 */
final class RecordingQueue implements DnsRefreshQueueInterface
{
    /** @var list<array{0: string, 1: string, 2: string}> tenant, connection, reason */
    public array $sent = [];

    /** Makes the next sends fail. */
    public bool $fail = false;

    public function enqueue(TenantRef $tenant, ConnectionId $connection, RefreshReason $reason): void
    {
        if ($this->fail) {
            throw new RuntimeException('queue down');
        }
        $this->sent[] = [$tenant->value, $connection->value, $reason->value];
    }
}

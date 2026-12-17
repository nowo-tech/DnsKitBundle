<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Bridge\Messenger;

use Nowo\DnsKitBundle\Application\DnsSnapshotMaintenance;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Handles {@see PurgeDnsConnection}: deletes the removing connection's snapshot in chunks, then its row. A lock
 * conflict is rethrown (Messenger retries; `connection:purge` finishes it anyway). A malformed message is dropped.
 */
#[AsMessageHandler]
final readonly class PurgeDnsConnectionHandler
{
    /**
     * Wires the maintenance.
     */
    public function __construct(private DnsSnapshotMaintenance $maintenance, private ?LoggerInterface $logger = null)
    {
    }

    /**
     * Purges; returns the rows deleted (null for a malformed message).
     */
    public function __invoke(PurgeDnsConnection $message): ?int
    {
        try {
            $tenant     = new TenantRef($message->tenant);
            $connection = new ConnectionId($message->connection);
        } catch (DnsKitException) {
            $this->logger?->warning('DNS kit dropped a malformed purge message.');

            return null;
        }

        return $this->maintenance->purgeConnection($tenant, $connection);
    }
}

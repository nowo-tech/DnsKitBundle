<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Bridge\Messenger;

use Nowo\DnsKitBundle\Application\DnsSnapshotRefresherInterface;
use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Dto\RefreshReport;
use Nowo\DnsKitBundle\Domain\Enum\RefreshReason;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Psr\Log\LoggerInterface;

/**
 * Handles {@see RefreshDnsConnection}: one refresh run in a system context (the tenant gate still applies; a gated
 * tenant, a missing or invalid connection and a held lease are skipped). A failed run is recorded in the refresh
 * state and is not retried by Messenger: the next request or scheduled run tries again. A malformed message is
 * dropped with a warning.
 */
final readonly class RefreshDnsConnectionHandler
{
    /**
     * Wires the refresher.
     */
    public function __construct(private DnsSnapshotRefresherInterface $refresher, private ?LoggerInterface $logger = null)
    {
    }

    /**
     * Runs the refresh and returns its report (null for a malformed message).
     */
    public function __invoke(RefreshDnsConnection $message): ?RefreshReport
    {
        try {
            $tenant     = new TenantRef($message->tenant);
            $connection = new ConnectionId($message->connection);
        } catch (DnsKitException) {
            $this->logger?->warning('DNS kit dropped a malformed refresh message.');

            return null;
        }

        return $this->refresher->refreshNow(DnsCommandContext::system($tenant), $connection, RefreshReason::tryFrom($message->reason) ?? RefreshReason::Manual);
    }
}

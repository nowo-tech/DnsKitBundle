<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Bridge\Messenger;

use LogicException;
use Nowo\DnsKitBundle\Application\DnsSnapshotRefresherInterface;
use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Dto\RefreshReport;
use Nowo\DnsKitBundle\Domain\Enum\RefreshReason;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Handles {@see RefreshDnsConnection}: one refresh run in a system context (the tenant gate still applies; a gated
 * tenant, a missing or invalid connection and a held lease are skipped). A run that fails with a kit error is recorded
 * in the refresh state and returns normally (no Messenger retry: the next request or scheduled run tries again); an
 * unexpected error is recorded too, then rethrown, so Messenger's retry policy applies to it. Run inside a
 * transaction (a `doctrine_transaction` middleware on the bus) the kit refuses to call the provider: that
 * `LogicException` is turned into an unrecoverable failure, never retried (route the message to a bus without that
 * middleware). A malformed message is dropped with a warning.
 */
#[AsMessageHandler]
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

        try {
            return $this->refresher->refreshNow(DnsCommandContext::system($tenant), $connection, RefreshReason::tryFrom($message->reason) ?? RefreshReason::Manual);
        } catch (LogicException $e) {
            throw new UnrecoverableMessageHandlingException('The DNS kit refresh cannot run inside a transaction: route RefreshDnsConnection to a bus without the doctrine_transaction middleware.', 0, $e);
        }
    }
}

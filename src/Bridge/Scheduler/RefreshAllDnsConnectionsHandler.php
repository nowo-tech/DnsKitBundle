<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Bridge\Scheduler;

use Nowo\DnsKitBundle\Application\DnsSnapshotMaintenance;
use Nowo\DnsKitBundle\Application\DnsSnapshotRefresher;
use Nowo\DnsKitBundle\Domain\Exception\ExceptionClass;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Throwable;

/**
 * Handles {@see RefreshAllDnsConnections}: one refresh request per active connection (debounced like any other
 * request), so the runs spread over the Messenger workers instead of one long scheduled message, then finishes the
 * connection removals left pending (no Messenger purge). A purge that fails (lock conflict, backlog) is logged and
 * resumed at the next tick; it never holds back the tick's refreshes (ZGB-L6), and a request that fails never holds back
 * the purge (ZGE-L3).
 */
#[AsMessageHandler]
final readonly class RefreshAllDnsConnectionsHandler
{
    /**
     * Wires the refresher, the maintenance and the logger.
     */
    public function __construct(private DnsSnapshotRefresher $refresher, private DnsSnapshotMaintenance $maintenance, private ?LoggerInterface $logger = null)
    {
    }

    /**
     * Sends the requests, then finishes pending connection removals (ZFY-F4); returns how many requests were sent.
     */
    public function __invoke(RefreshAllDnsConnections $message): int
    {
        // The message carries nothing: it only marks the schedule's tick.
        unset($message);
        $sent = 0;

        try {
            $sent = $this->refresher->enqueueAll();
        } catch (Throwable $e) {
            // A refused request (lock conflict, transport down) never starves the purge below (ZGE-L3).
            $this->logger?->warning('DNS kit could not send every scheduled refresh request; the next tick sends them.', ['exception_class' => ExceptionClass::of($e)]);
        }

        try {
            $this->maintenance->purgeRemovingConnections();
        } catch (Throwable $e) {
            $this->logger?->warning('DNS kit could not finish the pending connection removals; the next tick resumes them.', ['exception_class' => ExceptionClass::of($e)]);
        }

        return $sent;
    }
}

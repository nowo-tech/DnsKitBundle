<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Application;

use Nowo\DnsKitBundle\Domain\Model\WriteLogEntry;

/**
 * A provider write about to run (internal): its write-log entry, reserved when the context carries an idempotency
 * key, or the stored entry of an earlier call with the same key to replay.
 *
 * @internal
 */
final readonly class WriteTicket
{
    /**
     * Holds the ticket.
     */
    public function __construct(public WriteLogEntry $entry, public bool $reserved, public ?WriteLogEntry $replay = null)
    {
    }
}

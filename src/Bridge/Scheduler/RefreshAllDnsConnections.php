<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Bridge\Scheduler;

use Nowo\DnsKitBundle\Bridge\Messenger\RefreshDnsConnection;

/**
 * The scheduled message of the Scheduler bridge (`refresh.scheduler`): fan the refresh of every active connection out
 * into one {@see RefreshDnsConnection} each (only tenants whose gate is on are
 * refreshed: the gate is checked per run).
 */
final readonly class RefreshAllDnsConnections
{
}

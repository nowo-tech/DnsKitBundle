<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Enum;

/**
 * The state of a connection's snapshot refresh (contract section 9.2): never run, running under a lease, last run
 * succeeded, last run failed (the snapshot then keeps what the last good run and the applied chunks wrote).
 */
enum RefreshStatus: string
{
    case Idle    = 'idle';
    case Running = 'running';
    case Ok      = 'ok';
    case Failed  = 'failed';
}

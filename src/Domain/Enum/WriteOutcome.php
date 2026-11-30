<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Enum;

/**
 * Outcome of a write-log row: pending while the provider call runs (idempotency reservation, 0.1.0 addition), then done or failed.
 */
enum WriteOutcome: string
{
    case Pending = 'pending';
    case Done    = 'done';
    case Failed  = 'failed';
}

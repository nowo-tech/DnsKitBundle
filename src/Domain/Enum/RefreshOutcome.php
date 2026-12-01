<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Enum;

/**
 * What one refresh call did: refreshed the snapshot, skipped it (another run holds the lease, the tenant gate is off,
 * the connection needs a new token or is being removed) or failed (the error code is in the report and the state).
 */
enum RefreshOutcome: string
{
    case Refreshed = 'refreshed';
    case Skipped   = 'skipped';
    case Failed    = 'failed';
}

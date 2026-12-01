<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Enum;

/**
 * Where a refresh run failed (stored in `last_error_detail` and carried by `DnsSnapshotRefreshFailed`).
 */
enum RefreshPhase: string
{
    case Token   = 'token';
    case Zones   = 'zones';
    case Details = 'details';
    case Records = 'records';
    case Apply   = 'apply';
}

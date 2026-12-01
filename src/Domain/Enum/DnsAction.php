<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Enum;

/**
 * What a write did; the action of events, audit entries and write-log rows.
 */
enum DnsAction: string
{
    case ConnectionAdded       = 'connection_added';
    case TokenReplaced         = 'token_replaced';
    case ConnectionRelabelled  = 'connection_relabelled';
    case ConnectionRemoved     = 'connection_removed';
    case ConnectionChecked     = 'connection_checked';
    case ZoneCreated           = 'zone_created';
    case ZoneDeleted           = 'zone_deleted';
    case RecordCreated         = 'record_created';
    case RecordUpdated         = 'record_updated';
    case RecordDeleted         = 'record_deleted';
    case SnapshotRefreshed     = 'snapshot_refreshed';
    case SnapshotRefreshFailed = 'snapshot_refresh_failed';
}

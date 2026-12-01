<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\Event;

use Nowo\DnsKitBundle\Domain\Event\DnsConnectionAdded;
use Nowo\DnsKitBundle\Domain\Event\DnsConnectionChecked;
use Nowo\DnsKitBundle\Domain\Event\DnsConnectionRelabelled;
use Nowo\DnsKitBundle\Domain\Event\DnsConnectionRemoved;
use Nowo\DnsKitBundle\Domain\Event\DnsConnectionTokenReplaced;
use Nowo\DnsKitBundle\Domain\Event\DnsRecordCreated;
use Nowo\DnsKitBundle\Domain\Event\DnsRecordDeleted;
use Nowo\DnsKitBundle\Domain\Event\DnsRecordUpdated;
use Nowo\DnsKitBundle\Domain\Event\DnsSnapshotRefreshed;
use Nowo\DnsKitBundle\Domain\Event\DnsSnapshotRefreshFailed;
use Nowo\DnsKitBundle\Domain\Event\DnsZoneCreated;
use Nowo\DnsKitBundle\Domain\Event\DnsZoneDeleted;

/**
 * The names of the kit's events (contract section 13): each is the event class, dispatched after the bundle's unit;
 * the snapshot events after a refresh run (0.2.0). The access-check events (0.2.0) are dispatched for every person
 * check, before the action ({@see DnsAccessCheckEvent}); {@see self::all()} lists the domain events only.
 */
final class DnsKitEvents
{
    /** A connection was added. */
    public const CONNECTION_ADDED = DnsConnectionAdded::class;

    /** A connection's token was replaced. */
    public const CONNECTION_TOKEN_REPLACED = DnsConnectionTokenReplaced::class;

    /** A connection was renamed. */
    public const CONNECTION_RELABELLED = DnsConnectionRelabelled::class;

    /** A connection was removed. */
    public const CONNECTION_REMOVED = DnsConnectionRemoved::class;

    /** A connection's token was checked again. */
    public const CONNECTION_CHECKED = DnsConnectionChecked::class;

    /** A zone was created. */
    public const ZONE_CREATED = DnsZoneCreated::class;

    /** A zone was deleted. */
    public const ZONE_DELETED = DnsZoneDeleted::class;

    /** A record was created. */
    public const RECORD_CREATED = DnsRecordCreated::class;

    /** A record was changed. */
    public const RECORD_UPDATED = DnsRecordUpdated::class;

    /** A record was deleted. */
    public const RECORD_DELETED = DnsRecordDeleted::class;

    /** A refresh run finished (0.2.0). */
    public const SNAPSHOT_REFRESHED = DnsSnapshotRefreshed::class;

    /** A refresh run failed (0.2.0). */
    public const SNAPSHOT_REFRESH_FAILED = DnsSnapshotRefreshFailed::class;

    /** Access check about a connection or the DNS area (0.2.0). */
    public const CONNECTION_ACCESS_CHECK = 'nowo_dns_kit.connection_access_check';

    /** Access check about a zone (0.2.0). */
    public const ZONE_ACCESS_CHECK = 'nowo_dns_kit.zone_access_check';

    /** Access check about a record (0.2.0). */
    public const RECORD_ACCESS_CHECK = 'nowo_dns_kit.record_access_check';

    /**
     * Every event name.
     *
     * @return list<class-string>
     */
    public static function all(): array
    {
        return [self::CONNECTION_ADDED, self::CONNECTION_TOKEN_REPLACED, self::CONNECTION_RELABELLED, self::CONNECTION_REMOVED, self::CONNECTION_CHECKED, self::ZONE_CREATED, self::ZONE_DELETED, self::RECORD_CREATED, self::RECORD_UPDATED, self::RECORD_DELETED, self::SNAPSHOT_REFRESHED, self::SNAPSHOT_REFRESH_FAILED];
    }
}

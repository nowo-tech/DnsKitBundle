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
use Nowo\DnsKitBundle\Domain\Event\DnsZoneCreated;
use Nowo\DnsKitBundle\Domain\Event\DnsZoneDeleted;

/**
 * The names of the kit's events (contract section 13): each is the event class, dispatched after the bundle's unit.
 * The access-check events of the UI arrive with the 0.2.0 pages.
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

    /**
     * Every event name.
     *
     * @return list<class-string>
     */
    public static function all(): array
    {
        return [self::CONNECTION_ADDED, self::CONNECTION_TOKEN_REPLACED, self::CONNECTION_RELABELLED, self::CONNECTION_REMOVED, self::CONNECTION_CHECKED, self::ZONE_CREATED, self::ZONE_DELETED, self::RECORD_CREATED, self::RECORD_UPDATED, self::RECORD_DELETED];
    }
}

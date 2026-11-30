<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Domain\Enum\DnsAction;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

/**
 * A DNS kit domain event (contract section 13): dispatched after the bundle's unit ended, carrying ids, the action,
 * record types and names, and values with TXT hashed; never a token (connection events carry its last four
 * characters only).
 */
interface DnsEvent
{
    /**
     * The tenant.
     */
    public function tenant(): TenantRef;

    /**
     * Who acted (null for a system run).
     */
    public function actor(): ?ActorRef;

    /**
     * The connection.
     */
    public function connection(): ConnectionId;

    /**
     * What happened.
     */
    public function action(): DnsAction;

    /**
     * When.
     */
    public function occurredAt(): DateTimeImmutable;

    /**
     * The audit key (`dns.record.created`, ...).
     */
    public function auditKey(): string;

    /**
     * The audit fields of the event (scalars and lists only).
     *
     * @return array<string, array<string, scalar|null>|list<scalar>|scalar|null>
     */
    public function auditFields(): array;
}

<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Dto;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Domain\Event\DnsEvent;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

use const DATE_ATOM;

/**
 * One audit line (contract section 13): the key (`dns.record.created`, ...), who, which connection, when, and the
 * event's fields (ids, action, type and name; values with TXT hashed; never a token).
 */
final readonly class DnsAuditEntry
{
    /**
     * @param array<string, array<string, scalar|null>|list<scalar>|scalar|null> $fields
     */
    public function __construct(
        public string $key,
        public TenantRef $tenant,
        public ?ActorRef $actor,
        public ConnectionId $connection,
        public DateTimeImmutable $occurredAt,
        public array $fields,
    ) {
    }

    /**
     * The entry of an event.
     */
    public static function of(DnsEvent $event): self
    {
        return new self($event->auditKey(), $event->tenant(), $event->actor(), $event->connection(), $event->occurredAt(), $event->auditFields());
    }

    /**
     * As a plain array (log context, AuditKit details).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key'         => $this->key,
            'tenant'      => $this->tenant->value,
            'actor'       => $this->actor?->value,
            'connection'  => $this->connection->value,
            'occurred_at' => $this->occurredAt->format(DATE_ATOM),
        ] + $this->fields;
    }
}

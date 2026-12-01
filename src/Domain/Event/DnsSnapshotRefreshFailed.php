<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Domain\Enum\DnsAction;
use Nowo\DnsKitBundle\Domain\Enum\RefreshPhase;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

/**
 * A refresh run failed (contract section 13, 0.2.0): the `DNS_0xx` code, the phase and whether a later run may
 * succeed. The snapshot keeps the last good data plus the chunks this run had applied. Audited as
 * `dns.snapshot.refresh_failed`.
 */
final readonly class DnsSnapshotRefreshFailed implements DnsEvent
{
    use DnsEventFields;

    /** The action. */
    public const ACTION = DnsAction::SnapshotRefreshFailed;

    /**
     * Holds the event.
     */
    public function __construct(
        public TenantRef $tenant,
        public ?ActorRef $actor,
        public ConnectionId $connection,
        public DateTimeImmutable $occurredAt,
        public string $errorCode,
        public RefreshPhase $phase,
        public bool $transient,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function auditKey(): string
    {
        return 'dns.snapshot.refresh_failed';
    }

    /**
     * {@inheritDoc}
     */
    public function auditFields(): array
    {
        return ['action' => self::ACTION->value, 'error_code' => $this->errorCode, 'phase' => $this->phase->value, 'transient' => $this->transient];
    }
}

<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Domain\Enum\DnsAction;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

/**
 * The common accessors of {@see DnsEvent} over the promoted properties `tenant`, `actor`, `connection`, `occurredAt`
 * and the class constant `ACTION`.
 *
 * @phpstan-require-implements DnsEvent
 */
trait DnsEventFields
{
    /**
     * {@inheritDoc}
     */
    public function tenant(): TenantRef
    {
        return $this->tenant;
    }

    /**
     * {@inheritDoc}
     */
    public function actor(): ?ActorRef
    {
        return $this->actor;
    }

    /**
     * {@inheritDoc}
     */
    public function connection(): ConnectionId
    {
        return $this->connection;
    }

    /**
     * {@inheritDoc}
     */
    public function action(): DnsAction
    {
        return self::ACTION;
    }

    /**
     * {@inheritDoc}
     */
    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }
}

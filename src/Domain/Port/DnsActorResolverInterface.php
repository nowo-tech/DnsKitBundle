<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Port;

use Nowo\DnsKitBundle\Domain\Value\ActorRef;

/**
 * The current actor (default: the security user identifier, read on every call).
 */
interface DnsActorResolverInterface
{
    /**
     * The current actor, or null without one.
     */
    public function current(): ?ActorRef;
}

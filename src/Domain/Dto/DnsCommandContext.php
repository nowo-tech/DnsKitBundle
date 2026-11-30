<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Dto;

use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\IdempotencyKey;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

/**
 * Who calls a service (contract section 8): the tenant, the actor, whether it is a system run, and the optional
 * idempotency key of a write (Q-DNS-11). `system: true` skips the person check (the tenant gate still applies); the
 * bundle builds it only in its console commands. A host must never build it from a request.
 */
final readonly class DnsCommandContext
{
    /**
     * Holds the context.
     */
    public function __construct(
        public TenantRef $tenant,
        public ?ActorRef $actor,
        public bool $system = false,
        public ?IdempotencyKey $idempotencyKey = null,
    ) {
    }

    /**
     * A person's call.
     */
    public static function forActor(TenantRef $tenant, ?ActorRef $actor, ?IdempotencyKey $idempotencyKey = null): self
    {
        return new self($tenant, $actor, false, $idempotencyKey);
    }

    /**
     * A system run (console, scheduled job), optionally on behalf of an actor for the audit trail.
     */
    public static function system(TenantRef $tenant, ?ActorRef $actor = null, ?IdempotencyKey $idempotencyKey = null): self
    {
        return new self($tenant, $actor, true, $idempotencyKey);
    }
}

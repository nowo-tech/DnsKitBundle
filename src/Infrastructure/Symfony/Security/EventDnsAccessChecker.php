<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\Security;

use Nowo\DnsKitBundle\Domain\Enum\DnsPermission;
use Nowo\DnsKitBundle\Domain\Port\DnsAccessCheckerInterface;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\DnsSubjectRef;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Event\DnsAccessCheckEvent;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Wraps the configured {@see DnsAccessCheckerInterface} (0.2.0): asks it first, then dispatches the access-check
 * chain (connection, then zone, then record, as far as the subject goes) with its answer as the default, so a
 * listener may grant or deny a connection, a zone or a record; a deny at any level wins (a connection deny covers its
 * zones and records). Without listeners the answer is the checker's (deny by default). Stateless.
 */
final readonly class EventDnsAccessChecker implements DnsAccessCheckerInterface
{
    /**
     * Wires the checker and the dispatcher.
     */
    public function __construct(private DnsAccessCheckerInterface $inner, private EventDispatcherInterface $dispatcher)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function isGranted(DnsPermission $permission, TenantRef $tenant, ?ActorRef $actor, ?DnsSubjectRef $subject = null): bool
    {
        return DnsAccessCheckEvent::decideChain($this->dispatcher, $permission, $tenant, $actor, $subject, $this->inner->isGranted($permission, $tenant, $actor, $subject));
    }
}

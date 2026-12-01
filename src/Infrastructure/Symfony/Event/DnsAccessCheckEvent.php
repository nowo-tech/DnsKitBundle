<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\Event;

use Nowo\DnsKitBundle\Domain\Enum\DnsPermission;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\DnsSubjectRef;
use Nowo\DnsKitBundle\Domain\Value\ProviderRecordId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Symfony\Contracts\EventDispatcher\Event;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * The access-check events of the kit (contract section 13, house pattern REQ-UI-002; 0.2.0): dispatched for every
 * person check of the services and the pages, after the access checker answered (the tenant gate already passed). A
 * listener calls {@see self::grant()} or {@see self::deny()}; **a deny wins** over any grant, and without a listener
 * the checker's answer stands (deny by default). Request-scoped; ids only (no token, no record content).
 *
 * @see DnsKitEvents::CONNECTION_ACCESS_CHECK
 * @see DnsKitEvents::ZONE_ACCESS_CHECK
 * @see DnsKitEvents::RECORD_ACCESS_CHECK
 */
abstract class DnsAccessCheckEvent extends Event
{
    private bool $granted = false;

    private bool $denied = false;

    /**
     * Holds the check.
     */
    final public function __construct(
        public readonly DnsPermission $permission,
        public readonly TenantRef $tenant,
        public readonly ?ActorRef $actor,
        public readonly ?DnsSubjectRef $subject,
        public readonly bool $defaultGranted,
    ) {
    }

    /**
     * The event of a check: record, zone or connection by the most specific subject part.
     */
    public static function of(DnsPermission $permission, TenantRef $tenant, ?ActorRef $actor, ?DnsSubjectRef $subject, bool $defaultGranted): self
    {
        return match (true) {
            $subject?->record instanceof ProviderRecordId => new RecordAccessCheckEvent($permission, $tenant, $actor, $subject, $defaultGranted),
            $subject?->zone instanceof ProviderZoneId     => new ZoneAccessCheckEvent($permission, $tenant, $actor, $subject, $defaultGranted),
            default                                       => new ConnectionAccessCheckEvent($permission, $tenant, $actor, $subject, $defaultGranted),
        };
    }

    /**
     * The event name ({@see DnsKitEvents}).
     */
    abstract public function name(): string;

    /**
     * Dispatches the event and returns the decision.
     */
    public function decide(EventDispatcherInterface $dispatcher): bool
    {
        $dispatcher->dispatch($this, $this->name());

        return $this->isGranted();
    }

    /**
     * Grants the access (ignored once a listener denied it).
     */
    public function grant(): void
    {
        $this->granted = true; // @igor-ignore - request-scoped event, not a shared service
    }

    /**
     * Denies the access; final.
     */
    public function deny(): void
    {
        $this->denied = true; // @igor-ignore - request-scoped event, not a shared service
        $this->stopPropagation();
    }

    /**
     * Whether a listener denied it.
     */
    public function isDenied(): bool
    {
        return $this->denied;
    }

    /**
     * The decision: no deny, and a grant or the checker's answer.
     */
    public function isGranted(): bool
    {
        return !$this->denied && ($this->granted || $this->defaultGranted);
    }
}

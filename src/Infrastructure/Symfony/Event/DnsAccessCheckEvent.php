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
 * person check of the services and the pages, after the access checker answered (the tenant gate already passed), as
 * a chain from the broadest subject to the narrowest ({@see self::chain()}): the connection event always, then the
 * zone event when the check names a zone, then the record event when it names a record. A listener calls
 * {@see self::grant()} or {@see self::deny()}; **a deny at any level wins** over any grant, and without a listener the
 * checker's answer stands (deny by default). Request-scoped; ids only (no token, no record content).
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
     * Holds the check (`defaultGranted`: the decision before this level's listeners).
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
     * The event classes of a check, broadest first: the connection (or area) event, then the zone event when the
     * subject names a zone, then the record event when it names a record.
     *
     * @return list<class-string<self>>
     */
    public static function chain(?DnsSubjectRef $subject): array
    {
        $chain = [ConnectionAccessCheckEvent::class];
        if ($subject?->zone instanceof ProviderZoneId) {
            $chain[] = ZoneAccessCheckEvent::class;
        }
        if ($subject?->record instanceof ProviderRecordId) {
            $chain[] = RecordAccessCheckEvent::class;
        }

        return $chain;
    }

    /**
     * Dispatches the chain of a check: each level starts from the previous level's decision; the first deny ends it.
     */
    public static function decideChain(EventDispatcherInterface $dispatcher, DnsPermission $permission, TenantRef $tenant, ?ActorRef $actor, ?DnsSubjectRef $subject, bool $defaultGranted): bool
    {
        $granted = $defaultGranted;
        foreach (self::chain($subject) as $class) {
            $event   = new $class($permission, $tenant, $actor, $subject, $granted);
            $granted = $event->decide($dispatcher);
            if ($event->isDenied()) {
                return false;
            }
        }

        return $granted;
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

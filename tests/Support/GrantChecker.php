<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Support;

use Nowo\DnsKitBundle\Domain\Enum\DnsPermission;
use Nowo\DnsKitBundle\Domain\Port\DnsAccessCheckerInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsTenantGateInterface;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\DnsSubjectRef;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;

use function in_array;

/**
 * A host checker and gate for tests: `tenant|actor|permission` grants (`*` for any part), a set of disabled tenants,
 * and the subjects it was asked about.
 */
final class GrantChecker implements DnsAccessCheckerInterface, DnsTenantGateInterface
{
    /** @var list<DnsSubjectRef|null> */
    public array $subjects = [];

    /** @var (callable(DnsSubjectRef, DnsPermission): bool)|null per-object rule: true denies the permission on the subject */
    public $denies;

    /**
     * @param list<string> $grants
     * @param list<string> $disabled
     */
    public function __construct(public array $grants = ['*|*|*'], public array $disabled = [])
    {
    }

    public function isGranted(DnsPermission $permission, TenantRef $tenant, ?ActorRef $actor, ?DnsSubjectRef $subject = null): bool
    {
        $this->subjects[] = $subject;
        if ($subject instanceof DnsSubjectRef && $this->denies !== null && ($this->denies)($subject, $permission)) {
            return false;
        }
        foreach ([$tenant->value, '*'] as $t) {
            foreach ([$actor->value ?? '-', '*'] as $a) {
                foreach ([$permission->value, '*'] as $p) {
                    if (in_array($t . '|' . $a . '|' . $p, $this->grants, true)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    public function isEnabled(TenantRef $tenant): bool
    {
        return !in_array($tenant->value, $this->disabled, true);
    }
}

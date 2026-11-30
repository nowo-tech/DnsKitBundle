<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Port;

use Nowo\DnsKitBundle\Domain\Dto\DnsAuditEntry;

/**
 * Where audit entries go, after the bundle's unit ends (default: a PSR-3 log line; AuditKit bridge when installed).
 */
interface DnsAuditSinkInterface
{
    /**
     * Records one entry.
     */
    public function record(DnsAuditEntry $entry): void;
}

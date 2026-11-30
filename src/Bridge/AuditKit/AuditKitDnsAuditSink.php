<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Bridge\AuditKit;

use Nowo\AuditKitBundle\ActionLog\ActionLogRecorderInterface;
use Nowo\DnsKitBundle\Domain\Dto\DnsAuditEntry;
use Nowo\DnsKitBundle\Domain\Port\DnsAuditSinkInterface;

/**
 * {@see DnsAuditSinkInterface} on AuditKit's action log (`audit.auditkit`, on when AuditKit is installed and
 * registered): the entry's key as the action (`dns.record.created`, ...), its fields (ids, values with TXT hashed;
 * never a token) as the context, and the tenant as the scope. Runs after the kit's unit; AuditKit seals and stores it.
 */
final readonly class AuditKitDnsAuditSink implements DnsAuditSinkInterface
{
    /**
     * Wires the recorder.
     */
    public function __construct(private ActionLogRecorderInterface $recorder)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function record(DnsAuditEntry $entry): void
    {
        $this->recorder->recordAndFlush($entry->key, null, null, $entry->toArray(), $entry->tenant->value);
    }
}

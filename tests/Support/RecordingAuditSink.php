<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Support;

use Nowo\DnsKitBundle\Domain\Dto\DnsAuditEntry;
use Nowo\DnsKitBundle\Domain\Port\DnsAuditSinkInterface;
use RuntimeException;

/**
 * An audit sink that keeps every entry, or fails on demand.
 */
final class RecordingAuditSink implements DnsAuditSinkInterface
{
    /** @var list<DnsAuditEntry> */
    public array $entries = [];

    public bool $fail = false;

    public function record(DnsAuditEntry $entry): void
    {
        if ($this->fail) {
            throw new RuntimeException('audit store down');
        }
        $this->entries[] = $entry;
    }
}

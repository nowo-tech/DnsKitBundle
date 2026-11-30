<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Support;

use Nowo\DnsKitBundle\Domain\Dto\DnsAuditEntry;
use Nowo\DnsKitBundle\Domain\Port\DnsAuditSinkInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * The default {@see DnsAuditSinkInterface}: one PSR-3 line per entry on the `dns_kit` channel (static message, the
 * entry's ids and values with TXT hashed in the context; never a token). Without a logger it records nothing.
 */
final readonly class PsrLogDnsAuditSink implements DnsAuditSinkInterface
{
    /**
     * @param string $level a PSR-3 level
     */
    public function __construct(private ?LoggerInterface $logger = null, private string $level = LogLevel::INFO)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function record(DnsAuditEntry $entry): void
    {
        $this->logger?->log($this->level, 'DNS kit audit: {key}', $entry->toArray());
    }
}

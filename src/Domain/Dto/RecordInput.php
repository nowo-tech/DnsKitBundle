<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Dto;

use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Value\Priority;
use Nowo\DnsKitBundle\Domain\Value\RecordContent;
use Nowo\DnsKitBundle\Domain\Value\RecordName;
use Nowo\DnsKitBundle\Domain\Value\Ttl;

/**
 * A record to create (contract section 5.2). `proxied` is required for A / AAAA / CNAME when the provider supports
 * proxying and null otherwise, with no hidden default (Q-DNS-4); `priority` is required for MX / SRV and null
 * otherwise; `comment` is plain text of at most 100 characters. The services check these rules against the
 * provider's capabilities.
 */
final readonly class RecordInput
{
    /** The record type (that of the content). */
    public RecordType $type;

    /**
     * Holds the input.
     */
    public function __construct(
        public RecordName $name,
        public RecordContent $content,
        public Ttl $ttl,
        public ?bool $proxied = null,
        public ?Priority $priority = null,
        public ?string $comment = null,
    ) {
        $this->type = $content->type;
    }
}

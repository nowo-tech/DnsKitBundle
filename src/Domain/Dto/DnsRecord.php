<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Dto;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Value\Priority;
use Nowo\DnsKitBundle\Domain\Value\ProviderRecordId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\RecordContent;
use Nowo\DnsKitBundle\Domain\Value\RecordName;
use Nowo\DnsKitBundle\Domain\Value\Ttl;

/**
 * A record as the provider describes it (contract section 5.2). TXT content is public DNS data and is shown here;
 * events and audit carry its fingerprint only.
 */
final readonly class DnsRecord
{
    /**
     * Holds the record.
     */
    public function __construct(
        public ProviderRecordId $id,
        public ProviderZoneId $zoneId,
        public RecordType $type,
        public RecordName $name,
        public RecordContent $content,
        public Ttl $ttl,
        public ?bool $proxied,
        public bool $proxiable,
        public ?Priority $priority,
        public ?string $comment = null,
        public ?DateTimeImmutable $modifiedOn = null,
    ) {
    }

    /**
     * The values events and audit carry (TXT fingerprinted).
     */
    public function values(): DnsRecordValues
    {
        return DnsRecordValues::of($this->content, $this->ttl, $this->proxied, $this->priority);
    }
}

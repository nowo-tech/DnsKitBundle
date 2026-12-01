<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Dto;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Value\ProviderRecordId;
use Nowo\DnsKitBundle\Domain\Value\ZoneSnapshotId;

/**
 * A record as the snapshot holds it. The content is the canonical text the provider listed (TXT included: it is
 * public DNS data shown to `View` only; events and audit carry its fingerprint). `version` is the `expectedVersion`
 * of a later update or delete.
 */
final readonly class RecordSnapshotView
{
    /**
     * Holds the view.
     */
    public function __construct(
        public string $id,
        public ZoneSnapshotId $zone,
        public ProviderRecordId $providerRecordId,
        public RecordType $type,
        public string $name,
        public string $content,
        public int $ttl,
        public ?bool $proxied,
        public bool $proxiable,
        public ?int $priority,
        public ?string $comment,
        public ?DateTimeImmutable $providerModifiedOn,
        public int $version,
    ) {
    }
}

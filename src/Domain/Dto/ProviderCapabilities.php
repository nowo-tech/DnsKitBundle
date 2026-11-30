<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Dto;

use Nowo\DnsKitBundle\Domain\Enum\RecordType;

use function in_array;

/**
 * What a provider supports (Q-DNS-5): proxying, the lowest explicit TTL, the record types and the page sizes.
 */
final readonly class ProviderCapabilities
{
    /**
     * @param list<RecordType> $recordTypes
     */
    public function __construct(
        public bool $proxying,
        public int $minTtl,
        public array $recordTypes,
        public int $maxPerPageZones,
        public int $maxPerPageRecords,
    ) {
    }

    /**
     * Whether the provider manages the type.
     */
    public function supports(RecordType $type): bool
    {
        return in_array($type, $this->recordTypes, true);
    }
}

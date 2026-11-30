<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Dto;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Domain\Enum\ZoneStatus;
use Nowo\DnsKitBundle\Domain\Enum\ZoneType;
use Nowo\DnsKitBundle\Domain\Value\ProviderAccountId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\ZoneName;

/**
 * A zone as the provider describes it (contract section 5.2).
 */
final readonly class Zone
{
    /**
     * @param list<string> $nameServers the assigned name servers
     * @param list<string> $originalNameServers the name servers before the move to the provider
     */
    public function __construct(
        public ProviderZoneId $id,
        public ZoneName $name,
        public ZoneStatus $status,
        public bool $paused,
        public ZoneType $type,
        public ?string $planName,
        public array $nameServers,
        public array $originalNameServers,
        public ?string $originalRegistrar,
        public ProviderAccountId $accountId,
        public ?string $accountName,
        public ?DateTimeImmutable $createdOn = null,
        public ?DateTimeImmutable $modifiedOn = null,
        public ?DateTimeImmutable $activatedOn = null,
    ) {
    }
}

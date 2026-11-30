<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Dto;

/**
 * A zone just created, with the name servers the registrar must point at.
 */
final readonly class CreatedZone
{
    /**
     * @param list<string> $nameServers
     */
    public function __construct(public Zone $zone, public array $nameServers)
    {
    }
}

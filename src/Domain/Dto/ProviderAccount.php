<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Dto;

use Nowo\DnsKitBundle\Domain\Value\ProviderAccountId;

/**
 * A provider account a token can reach (needed to create a zone, contract F2). The name is display text, already
 * cleaned of control characters and bounded by the adapter.
 */
final readonly class ProviderAccount
{
    /**
     * Holds the account.
     */
    public function __construct(public ProviderAccountId $id, public string $name)
    {
    }
}

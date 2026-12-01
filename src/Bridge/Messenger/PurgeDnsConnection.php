<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Bridge\Messenger;

/**
 * The Messenger message of a removed connection's purge (audit ZFY-F4): ids only, plain strings. Route it to an
 * asynchronous transport, like {@see RefreshDnsConnection}.
 */
final readonly class PurgeDnsConnection
{
    /**
     * Holds the request.
     */
    public function __construct(public string $tenant, public string $connection)
    {
    }
}

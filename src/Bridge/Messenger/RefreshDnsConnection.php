<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Bridge\Messenger;

/**
 * The Messenger message of one refresh request (contract section 9.1): ids and the reason only, as plain strings so
 * any serializer carries it; never a token. Route it to an asynchronous transport.
 */
final readonly class RefreshDnsConnection
{
    /**
     * Holds the request.
     */
    public function __construct(public string $tenant, public string $connection, public string $reason)
    {
    }
}

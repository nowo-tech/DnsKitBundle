<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Testing;

use Nowo\OutboundUrlGuardBundle\Dns\HostnameDnsLookupInterface;

use const DNS_A;

/**
 * A DNS lookup for tests and demos: every host name resolves to the fixed IPv4 address (default: a public address),
 * so OutboundUrlGuard pins it without a real lookup. Give it a private or metadata address to test the guard.
 */
final readonly class StaticDnsLookup implements HostnameDnsLookupInterface
{
    /**
     * @param string $ipv4 the address every name resolves to
     */
    public function __construct(private string $ipv4 = '104.16.132.229')
    {
    }

    /**
     * {@inheritDoc}
     */
    public function dnsGetRecord(string $hostname, int $type): array
    {
        return $type === DNS_A ? [['host' => $hostname, 'type' => 'A', 'ip' => $this->ipv4]] : [];
    }

    /**
     * {@inheritDoc}
     */
    public function hostByNameL(string $hostname): array
    {
        return [$this->ipv4];
    }
}

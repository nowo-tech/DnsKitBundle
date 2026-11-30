<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Port;

/**
 * New bundle ids (UUIDv7, lower case).
 */
interface DnsIdGeneratorInterface
{
    /**
     * A new UUIDv7.
     */
    public function next(): string;
}

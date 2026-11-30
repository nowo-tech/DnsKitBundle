<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Support;

use Nowo\DnsKitBundle\Domain\Port\DnsIdGeneratorInterface;
use Symfony\Component\Uid\UuidV7;

/**
 * {@see DnsIdGeneratorInterface} with Symfony UID (UUIDv7, lower case).
 */
final readonly class UuidV7IdGenerator implements DnsIdGeneratorInterface
{
    /**
     * {@inheritDoc}
     */
    public function next(): string
    {
        return (new UuidV7())->toRfc4122();
    }
}

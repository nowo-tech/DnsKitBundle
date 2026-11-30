<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Value;

use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;

/**
 * Who acted (the host user id), exact; null in a context means a system run.
 */
final readonly class ActorRef
{
    /**
     * @param string $value {@see ExactId::PATTERN}
     *
     * @throws DnsValidationException
     */
    public function __construct(public string $value)
    {
        if (!ExactId::isValid($value)) {
            throw new DnsValidationException('actor_invalid');
        }
    }

    /**
     * Byte-exact equality.
     */
    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}

<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\Security;

use Nowo\DnsKitBundle\Domain\Port\DnsActorResolverInterface;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\ExactId;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * The default {@see DnsActorResolverInterface}: the security user identifier (read on every call, worker safe), or
 * null without a user or when the identifier is not an exact id.
 */
final readonly class SecurityActorResolver implements DnsActorResolverInterface
{
    /**
     * Wires the token storage (absent without SecurityBundle).
     */
    public function __construct(private ?TokenStorageInterface $tokens = null)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function current(): ?ActorRef
    {
        $identifier = $this->tokens?->getToken()?->getUserIdentifier();

        return $identifier !== null && ExactId::isValid($identifier) ? new ActorRef($identifier) : null;
    }
}

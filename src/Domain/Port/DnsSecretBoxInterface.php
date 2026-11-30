<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Port;

use Nowo\DnsKitBundle\Domain\Exception\DnsSecretKeyUnavailableException;
use Nowo\DnsKitBundle\Domain\Exception\DnsSecretUnsealException;
use Nowo\DnsKitBundle\Domain\Value\DnsApiToken;
use Nowo\DnsKitBundle\Domain\Value\SealedSecret;
use Nowo\DnsKitBundle\Domain\Value\SecretContext;
use SensitiveParameter;

/**
 * Seals and opens provider tokens with authenticated encryption bound to a {@see SecretContext} (Q-DNS-2): a token
 * sealed for one tenant or connection does not open for another. Default: `SodiumDnsSecretBox` (env-only keys);
 * Beacon: the DoctrineEncrypt bridge. Implementations keep no plaintext between calls and no cache of opened tokens.
 */
interface DnsSecretBoxInterface
{
    /**
     * Seals a token for the context with the current key.
     *
     * @throws DnsSecretKeyUnavailableException the current key cannot be used
     */
    public function seal(#[SensitiveParameter] string $plaintext, SecretContext $context): SealedSecret;

    /**
     * Opens a sealed token for the context.
     *
     * @throws DnsSecretUnsealException wrong key, tampering, or another context
     * @throws DnsSecretKeyUnavailableException the key id is not configured (the value is kept)
     */
    public function unseal(SealedSecret $sealed, SecretContext $context): DnsApiToken;

    /**
     * The key id new seals use (`nowo:dns-kit:secrets:rotate` re-seals the others).
     */
    public function currentKeyId(): string;
}

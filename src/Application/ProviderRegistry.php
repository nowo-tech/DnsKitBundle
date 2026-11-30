<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Application;

use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use Nowo\DnsKitBundle\Domain\Port\DnsProviderInterface;
use Nowo\DnsKitBundle\Domain\Value\ProviderKey;

use function array_key_first;

/**
 * The registered provider adapters by key (tag `nowo_dns_kit.provider`). Stateless; the adapters are stateless too.
 */
final readonly class ProviderRegistry
{
    /** @var array<string, DnsProviderInterface> */
    private array $providers;

    /**
     * @param iterable<DnsProviderInterface> $providers
     */
    public function __construct(iterable $providers)
    {
        $byKey = [];
        foreach ($providers as $provider) {
            $byKey[$provider->key()->value] ??= $provider;
        }
        $this->providers = $byKey;
    }

    /**
     * The adapter of a key.
     *
     * @throws DnsValidationException `provider_unknown`
     */
    public function get(ProviderKey $key): DnsProviderInterface
    {
        return $this->providers[$key->value] ?? throw new DnsValidationException('provider_unknown');
    }

    /**
     * The default provider: `cloudflare` when registered, else the first one.
     *
     * @throws DnsValidationException `provider_unknown` when none is registered
     */
    public function defaultKey(): ProviderKey
    {
        if (isset($this->providers[ProviderKey::CLOUDFLARE])) {
            return new ProviderKey(ProviderKey::CLOUDFLARE);
        }
        $first = array_key_first($this->providers);

        return $first !== null ? new ProviderKey($first) : throw new DnsValidationException('provider_unknown');
    }

    /**
     * The registered keys.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        $keys = [];
        foreach ($this->providers as $key => $provider) {
            $keys[] = (string) $key;
        }

        return $keys;
    }
}

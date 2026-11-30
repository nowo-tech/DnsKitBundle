<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Support;

use Nowo\DnsKitBundle\Domain\Port\DnsKitSettingsProviderInterface;
use Nowo\DnsKitBundle\Domain\Settings\DnsKitSettings;

/**
 * The default {@see DnsKitSettingsProviderInterface} (REQ-RUNTIME-004 rule 2): the bundle configuration (and the
 * `%env()%` values in it), clamped and validated by {@see DnsKitSettings::fromArray()} on every call.
 */
final readonly class ConfiguredDnsKitSettingsProvider implements DnsKitSettingsProviderInterface
{
    /**
     * @param array<string, mixed> $values keyed like {@see DnsKitSettings::definitions()}
     */
    public function __construct(private array $values)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function settings(): DnsKitSettings
    {
        return DnsKitSettings::fromArray($this->values);
    }
}

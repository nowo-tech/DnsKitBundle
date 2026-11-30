<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Support;

use Nowo\DnsKitBundle\Domain\Port\DnsKitSettingsProviderInterface;
use Nowo\DnsKitBundle\Domain\Settings\DnsKitSettings;

/**
 * Settings a test can change between calls.
 */
final class FixedSettings implements DnsKitSettingsProviderInterface
{
    public function __construct(public DnsKitSettings $settings = new DnsKitSettings())
    {
    }

    public function settings(): DnsKitSettings
    {
        return $this->settings;
    }
}

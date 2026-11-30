<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Port;

use Nowo\DnsKitBundle\Domain\Settings\DnsKitSettings;

/**
 * Serves the kit's runtime settings (REQ-RUNTIME-004 rule 1): asked on every use, so a value stored in a database is
 * used by the next call without a container rebuild. The default reads the bundle configuration (env); the Instance
 * Settings bridge reads the `dns_kit` section; a host aliases this interface to its own service. The bundle clamps and
 * validates what it receives; env-only settings never come from a database.
 */
interface DnsKitSettingsProviderInterface
{
    /**
     * The settings in force now.
     */
    public function settings(): DnsKitSettings;
}

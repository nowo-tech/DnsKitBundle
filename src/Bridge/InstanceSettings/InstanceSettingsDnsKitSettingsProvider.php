<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Bridge\InstanceSettings;

use Nowo\DnsKitBundle\Domain\Port\DnsKitSettingsProviderInterface;
use Nowo\DnsKitBundle\Domain\Settings\DnsKitSettings;
use Nowo\InstanceSettingsBundle\Settings\InstanceSettingsInterface;
use Throwable;

use function str_replace;

/**
 * {@see DnsKitSettingsProviderInterface} over the `dns_kit` Instance Settings section (REQ-RUNTIME-004 rule 2, opt-in
 * with `instance_settings.enabled: true`): every runtime setting stored there (overridden) wins, every other one falls
 * back to the bundle configuration. Env-only settings (`outbound.enabled`, the keys, the service ids) never come from the
 * database (rule 6). The bundle validates and clamps every value ({@see DnsKitSettings::fromArray()}); a store that
 * cannot be read gives the configuration. Stateless: each call reads the store (its memo lasts one request).
 */
final readonly class InstanceSettingsDnsKitSettingsProvider implements DnsKitSettingsProviderInterface
{
    /** The Instance Settings section. */
    public const SECTION = 'dns_kit';

    /**
     * Wires the store and the configuration fallback.
     */
    public function __construct(private InstanceSettingsInterface $store, private DnsKitSettingsProviderInterface $fallback)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function settings(): DnsKitSettings
    {
        $fallback = $this->fallback->settings();
        $values   = $fallback->toArray();

        try {
            foreach (DnsKitSettings::runtimeDefinitions() as $definition) {
                $key = self::SECTION . '.' . self::field($definition->key);
                if ($this->store->isOverridden($key)) {
                    $values[$definition->key] = $this->store->get($key);
                }
            }
        } catch (Throwable) {
            return $fallback;
        }
        $values['outbound.enabled'] = $fallback->outboundEnabled;

        return DnsKitSettings::fromArray($values);
    }

    /**
     * The section field of a setting key (`outbound.timeout` => `outbound_timeout`).
     */
    public static function field(string $key): string
    {
        return str_replace('.', '_', $key);
    }
}

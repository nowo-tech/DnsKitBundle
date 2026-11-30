<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Bridge\InstanceSettings;

use Nowo\DnsKitBundle\Domain\Port\DnsKitSettingsProviderInterface;
use Nowo\DnsKitBundle\Domain\Settings\DnsKitSettings;
use Nowo\DnsKitBundle\Domain\Settings\SettingDefinition;
use Nowo\InstanceSettingsBundle\Section\AbstractSettingsSection;
use Nowo\InstanceSettingsBundle\Section\SectionFallbackProviderInterface;
use Nowo\InstanceSettingsBundle\Section\SettingFallback;
use Nowo\InstanceSettingsBundle\Section\SettingField;

use function array_combine;
use function is_bool;
use function is_int;

/**
 * The `dns_kit` Instance Settings section (registered with `instance_settings.enabled: true` when
 * NowoInstanceSettingsBundle is installed): the runtime settings only (timeouts, retries, response cap, connections
 * per tenant, zone-delete rule, audit mode). Empty fields fall back to the bundle configuration, which the section
 * also offers to `nowo:instance-settings:seed-from-fallbacks`.
 */
final class DnsKitSettingsSection extends AbstractSettingsSection implements SectionFallbackProviderInterface
{
    /**
     * @param DnsKitSettingsProviderInterface $fallbacks the bundle configuration, copied by the seed
     */
    public function __construct(private readonly DnsKitSettingsProviderInterface $fallbacks)
    {
    }

    /**
     * `dns_kit`.
     */
    public function getName(): string
    {
        return InstanceSettingsDnsKitSettingsProvider::SECTION;
    }

    /**
     * Section title key.
     */
    public function getLabel(): string
    {
        return 'settings.label';
    }

    /**
     * `NowoDnsKitBundle`.
     */
    public function getTranslationDomain(): string
    {
        return 'NowoDnsKitBundle';
    }

    /**
     * Intro key.
     */
    public function getIntro(): string
    {
        return 'settings.intro';
    }

    /**
     * `tabler:world-www`.
     */
    public function getIcon(): string
    {
        return 'tabler:world-www';
    }

    /**
     * Fields in form order (the runtime settings).
     *
     * @return iterable<SettingField>
     */
    public function getFields(): iterable
    {
        foreach (DnsKitSettings::runtimeDefinitions() as $definition) {
            $field = InstanceSettingsDnsKitSettingsProvider::field($definition->key);
            $label = 'settings.' . $field;
            yield match ($definition->type) {
                SettingDefinition::BOOL => SettingField::bool($field, false, $label),
                SettingDefinition::ENUM => SettingField::choice($field, array_combine($definition->choices, $definition->choices), null, $label),
                default                 => SettingField::int($field, null, $label),
            };
        }
    }

    /**
     * The bundle configuration values, for the seed.
     *
     * @return iterable<SettingFallback>
     */
    public function getFallbacks(): iterable
    {
        $values = $this->fallbacks->settings()->toArray();
        foreach (DnsKitSettings::runtimeDefinitions() as $definition) {
            $value = $values[$definition->key];
            yield SettingFallback::plain(InstanceSettingsDnsKitSettingsProvider::field($definition->key), is_bool($value) || is_int($value) ? $value : (string) $value);
        }
    }
}

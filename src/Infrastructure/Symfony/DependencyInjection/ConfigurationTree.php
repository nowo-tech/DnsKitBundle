<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\DependencyInjection;

use Nowo\DnsKitBundle\Domain\Settings\DnsKitSettings;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;

use function array_is_list;
use function is_array;
use function is_string;
use function preg_match;

/**
 * The strict configuration tree of `nowo_dns_kit` (contract section 15, REQ-SF-006): unknown keys are refused, ranges
 * and cross-field rules fail the container build. Only the 0.1.0 keys exist (the snapshot, refresh and UI keys arrive
 * with 0.2.0). The runtime settings ({@see DnsKitSettings::definitions()}) are read through the settings port on every
 * use; everything else is bootstrap and env-only.
 */
final class ConfigurationTree
{
    /** Role list of the area default. */
    private const ADMIN = ['ROLE_ADMIN'];

    /**
     * Defines the tree under the root node.
     */
    public static function define(ArrayNodeDefinition $root): void
    {
        $children = $root->children();
        self::bootstrap($children);
        self::secrets($children);
        self::runtime($children);
        self::security($children);
        $children->end();

        $root
            ->validate()
                ->ifTrue(static function (mixed $config): bool {
                    $security = is_array($config) && is_array($config['security'] ?? null) ? $config['security'] : [];

                    return ($security['access_checker'] ?? null) === 'allow_all' && ($security['allow_unauthenticated'] ?? false) !== true;
                })
                ->thenInvalid('nowo_dns_kit.security.access_checker: allow_all needs allow_unauthenticated: true (demos only).')
            ->end();
    }

    /**
     * `doctrine.*`, `providers.*`, the port service ids, `instance_settings`.
     */
    private static function bootstrap(NodeBuilder $children): void
    {
        $children
            ->arrayNode('doctrine')
                ->addDefaultsIfNotSet()
                ->children()
                    ->scalarNode('entity_manager')->info('Entity manager whose connection holds the kit tables (null: the default one).')->defaultNull()->end()
                    ->scalarNode('table_prefix')
                        ->defaultValue('nowo_')
                        ->validate()
                            ->ifTrue(static fn (mixed $prefix): bool => !is_string($prefix) || preg_match('/\A([a-z][a-z0-9_]{0,15})?\z/D', $prefix) !== 1)
                            ->thenInvalid('nowo_dns_kit.doctrine.table_prefix must be empty or match [a-z][a-z0-9_]{0,15}; got %s.')
                        ->end()
                    ->end()
                    ->enumNode('mapping')->values(['xml', 'attribute'])->defaultValue('xml')->end()
                ->end()
            ->end()
            ->arrayNode('providers')
                ->addDefaultsIfNotSet()
                ->children()
                    ->arrayNode('cloudflare')
                        ->addDefaultsIfNotSet()
                        ->children()
                            ->booleanNode('enabled')->defaultTrue()->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
            ->scalarNode('gate')->info('Service id of a DnsTenantGateInterface (default: every tenant enabled).')->defaultNull()->end()
            ->scalarNode('tenant_resolver')->info('Service id of a DnsTenantResolverInterface (default: the single tenant "default").')->defaultNull()->end()
            ->scalarNode('actor_resolver')->info('Service id of a DnsActorResolverInterface (default: the security user identifier).')->defaultNull()->end()
            ->scalarNode('settings_provider')->info('Service id of a DnsKitSettingsProviderInterface (default: this configuration).')->defaultNull()->end()
            ->arrayNode('instance_settings')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('enabled')->info('Serve the runtime settings from the Instance Settings section "dns_kit" (needs nowo-tech/instance-settings-bundle ^1.25).')->defaultFalse()->end()
                ->end()
            ->end()
            ->arrayNode('audit')
                ->addDefaultsIfNotSet()
                ->children()
                    ->scalarNode('fail_mode')->info('log or strict: what an audit failure after a provider write does (runtime setting; invalid = strict).')->defaultValue(DnsKitSettings::AUDIT_LOG)->end()
                    ->scalarNode('sink')->info('Service id of a DnsAuditSinkInterface (default: AuditKit when installed, else a PSR-3 log line).')->defaultNull()->end()
                    ->booleanNode('auditkit')->info('Use the AuditKit bridge when AuditKit is installed and registered.')->defaultTrue()->end()
                    ->enumNode('log_level')->values(['debug', 'info', 'notice', 'warning'])->defaultValue('info')->end()
                ->end()
            ->end();
    }

    /**
     * `secrets.*` (env-only: the root keys are secrets).
     */
    private static function secrets(NodeBuilder $children): void
    {
        $children
            ->arrayNode('secrets')
                ->addDefaultsIfNotSet()
                ->children()
                    ->scalarNode('box')->info('null (sodium with keys below), "doctrine_encrypt" (DoctrineEncrypt bridge) or a DnsSecretBoxInterface service id.')->defaultNull()->end()
                    ->variableNode('keys')
                        ->info('Key id => base64 of 32 random bytes, from the environment only: \'%env(json:NOWO_DNS_KIT_KEYS)%\'.')
                        ->defaultValue([])
                        ->validate()
                            ->ifTrue(static fn (mixed $keys): bool => !is_string($keys) && (!is_array($keys) || ($keys !== [] && array_is_list($keys))))
                            ->thenInvalid('nowo_dns_kit.secrets.keys must map key ids to base64 keys (or be an %%env(json:...)%% value).')
                        ->end()
                    ->end()
                    ->scalarNode('current_key_id')->info('The key id that seals new tokens (environment).')->defaultNull()->end()
                    ->arrayNode('doctrine_encrypt')
                        ->addDefaultsIfNotSet()
                        ->children()
                            ->scalarNode('profile')->info('DoctrineEncrypt profile that seals (null: the default one).')->defaultNull()->end()
                            ->scalarNode('key_id')->defaultValue('doctrine_encrypt')->end()
                            ->booleanNode('allow_custom')->info('Accept an encryptor other than Halite or Defuse (it must be authenticated).')->defaultFalse()->end()
                            ->arrayNode('previous')
                                ->info('Key id => DoctrineEncrypt profile (null: the default one) of tokens sealed before a rotation.')
                                ->useAttributeAsKey('key_id')
                                ->scalarPrototype()->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * The runtime settings (served by the settings port; env or database).
     */
    private static function runtime(NodeBuilder $children): void
    {
        $children
            ->arrayNode('outbound')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('enabled')->info('Kill switch of every provider call (env-only security control).')->defaultTrue()->end()
                    ->enumNode('backoff')
                        ->info('When a run may wait and retry: auto (only the cli SAPI: console and Messenger), always, never. Hosts serving HTTP from the cli SAPI (RoadRunner, Swoole, ReactPHP) set never (bootstrap).')
                        ->values(['auto', 'always', 'never'])->defaultValue('auto')
                    ->end()
                    ->integerNode('timeout')->min(1)->max(60)->defaultValue(10)->end()
                    ->integerNode('max_duration')->min(1)->max(120)->defaultValue(20)->end()
                    ->integerNode('max_response_bytes')->min(65536)->max(67108864)->defaultValue(8388608)->end()
                    ->integerNode('retries')->min(0)->max(5)->defaultValue(2)->end()
                    ->integerNode('max_backoff_seconds')->min(0)->max(300)->defaultValue(60)->end()
                ->end()
            ->end()
            ->arrayNode('limits')
                ->addDefaultsIfNotSet()
                ->children()
                    ->integerNode('max_connections_per_tenant')->min(1)->max(100)->defaultValue(10)->end()
                ->end()
            ->end()
            ->arrayNode('zone_delete')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('require_no_records')->defaultFalse()->end()
                ->end()
            ->end();
    }

    /**
     * `security.*` (REQ-UI-002 canonical keys of the default access checker).
     */
    private static function security(NodeBuilder $children): void
    {
        $children
            ->arrayNode('security')
                ->addDefaultsIfNotSet()
                ->children()
                    ->arrayNode('access_roles')->scalarPrototype()->end()->defaultValue(self::ADMIN)->end()
                    ->scalarNode('access_checker')->info('null (role-based default), "allow_all" (demos, needs allow_unauthenticated) or a DnsAccessCheckerInterface service id.')->defaultNull()->end()
                    ->booleanNode('allow_unauthenticated')->defaultFalse()->end()
                    ->arrayNode('dashboard_roles')->info('View (default []: nobody).')->scalarPrototype()->end()->defaultValue([])->end()
                    ->arrayNode('manage_roles')->info('Create / Edit / Delete zones and records (default []: nobody).')->scalarPrototype()->end()->defaultValue([])->end()
                    ->arrayNode('settings_roles')->info('Manage connections (default []: nobody).')->scalarPrototype()->end()->defaultValue([])->end()
                ->end()
            ->end();
    }
}

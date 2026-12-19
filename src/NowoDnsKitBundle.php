<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle;

use Nowo\DnsKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler\DnsKitPass;
use Nowo\DnsKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler\HttpClientCheckPass;
use Nowo\DnsKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler\TwigPathsPass;
use Nowo\DnsKitBundle\Infrastructure\Symfony\DependencyInjection\ConfigurationTree;
use Nowo\DnsKitBundle\Infrastructure\Symfony\DependencyInjection\ServiceDefinitions;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function array_key_exists;
use function array_key_first;
use function is_array;
use function is_string;

/**
 * DNS management for multi-tenant Symfony hosts (contract v0.1): per-tenant provider connections with sealed API
 * tokens, a provider-neutral port with a Cloudflare adapter, idempotent zone and record writes, access / tenant /
 * actor ports and post-commit events.
 *
 * 0.1 ships the port, the Cloudflare adapter, connections, the services, the console commands and the provider
 * contract test kit; 0.2 adds the snapshot (leased, chunked refresh with Messenger and Scheduler bridges, reader,
 * tombstones, purges, tenant erasure) and the optional read-only UiKit pages.
 *
 * @author Héctor Franco Aceituno <hectorfranco@nowo.tech>
 * @copyright 2026 Nowo.tech
 */
final class NowoDnsKitBundle extends AbstractBundle
{
    /** Configuration root and service / parameter prefix. */
    public const ALIAS = 'nowo_dns_kit';

    /** Translation domain. */
    public const TRANSLATION_DOMAIN = 'NowoDnsKitBundle';

    /** Doctrine mapping name. */
    public const MAPPING_NAME = 'NowoDnsKitBundle';

    /** Doctrine mapping name of the snapshot tables (0.2.0, `snapshot.enabled`). */
    public const SNAPSHOT_MAPPING_NAME = 'NowoDnsKitBundleSnapshot';

    protected string $extensionAlias = self::ALIAS;

    /**
     * The bundle's resources live in `src/Resources`.
     */
    public function getPath(): string
    {
        return __DIR__;
    }

    /**
     * Adds the kit's passes (AuditKit sink, refresh queue and guard checker choices; Twig paths; 0.3.2: HTTP client
     * warnings).
     */
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass(new DnsKitPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 10);
        $container->addCompilerPass(new TwigPathsPass());
        // 0.3.2 (ZMY-L1 / ZMY-L2): after every other pass of this phase, so the framework's tracing decorators exist.
        $container->addCompilerPass(new HttpClientCheckPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -1000);
    }

    /**
     * The strict configuration tree (contract section 15).
     */
    public function configure(DefinitionConfigurator $definition): void
    {
        ConfigurationTree::define($definition->rootNode());
    }

    /**
     * Registers the read-only mapping of the kit tables (XML by default, attributes on request) on the configured
     * entity manager, so schema tools, migrations and a host's drift gate see them.
     */
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if (!$builder->hasExtension('doctrine')) {
            return;
        }
        $manager  = null;
        $mapping  = 'xml';
        $snapshot = false;
        foreach ($builder->getExtensionConfig(self::ALIAS) as $config) {
            $doctrine = is_array($config) && is_array($config['doctrine'] ?? null) ? $config['doctrine'] : [];
            if (is_array($config) && is_array($config['snapshot'] ?? null) && array_key_exists('enabled', $config['snapshot'])) {
                $snapshot = $config['snapshot']['enabled'] === true;
            }
            if (array_key_exists('entity_manager', $doctrine)) {
                $manager = is_string($doctrine['entity_manager']) && $doctrine['entity_manager'] !== '' ? $doctrine['entity_manager'] : null;
            }
            if (($doctrine['mapping'] ?? null) === 'attribute') {
                $mapping = 'attribute';
            }
        }
        $manager ??= $this->defaultEntityManager($builder);
        $mappings = [self::MAPPING_NAME => [
            'type'      => $mapping,
            'dir'       => $mapping === 'xml' ? __DIR__ . '/Resources/config/doctrine' : __DIR__ . '/Infrastructure/Doctrine/Entity',
            'prefix'    => 'Nowo\DnsKitBundle\Infrastructure\Doctrine\Entity',
            'is_bundle' => false,
        ]];
        if ($snapshot) {
            // 0.2.0: the snapshot tables exist only for hosts that enable the snapshot (no new table otherwise).
            $mappings[self::SNAPSHOT_MAPPING_NAME] = [
                'type'      => $mapping,
                'dir'       => $mapping === 'xml' ? __DIR__ . '/Resources/config/doctrine-snapshot' : __DIR__ . '/Infrastructure/Doctrine/SnapshotEntity',
                'prefix'    => 'Nowo\DnsKitBundle\Infrastructure\Doctrine\SnapshotEntity',
                'is_bundle' => false,
            ];
        }
        $builder->prependExtensionConfig('doctrine', ['orm' => ['entity_managers' => [$manager => ['mappings' => $mappings]]]]);
    }

    /**
     * Registers the services.
     *
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        ServiceDefinitions::register($builder, $config);
    }

    /**
     * The host's default entity manager name: `doctrine.orm.default_entity_manager`, else the first declared one, else
     * `default` (DoctrineBundle's own rule).
     */
    private function defaultEntityManager(ContainerBuilder $builder): string
    {
        $first = null;
        foreach ($builder->getExtensionConfig('doctrine') as $doctrine) {
            $orm = is_array($doctrine) && is_array($doctrine['orm'] ?? null) ? $doctrine['orm'] : [];
            if (is_string($orm['default_entity_manager'] ?? null) && $orm['default_entity_manager'] !== '') {
                return $orm['default_entity_manager'];
            }
            if ($first === null && is_array($orm['entity_managers'] ?? null) && $orm['entity_managers'] !== []) {
                $first = (string) array_key_first($orm['entity_managers']);
            }
        }

        return $first ?? 'default';
    }
}

<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\DependencyInjection;

use Nowo\DnsKitBundle\Application\ConnectionAccess;
use Nowo\DnsKitBundle\Application\DnsConnectionService;
use Nowo\DnsKitBundle\Application\DnsConnectionServiceInterface;
use Nowo\DnsKitBundle\Application\DnsKitGuard;
use Nowo\DnsKitBundle\Application\DnsRecordService;
use Nowo\DnsKitBundle\Application\DnsRecordServiceInterface;
use Nowo\DnsKitBundle\Application\DnsWriteExecutor;
use Nowo\DnsKitBundle\Application\DnsZoneService;
use Nowo\DnsKitBundle\Application\DnsZoneServiceInterface;
use Nowo\DnsKitBundle\Application\ProviderRegistry;
use Nowo\DnsKitBundle\Application\SecretRotation;
use Nowo\DnsKitBundle\Bridge\AuditKit\AuditKitDnsAuditSink;
use Nowo\DnsKitBundle\Bridge\DoctrineEncrypt\DoctrineEncryptDnsSecretBox;
use Nowo\DnsKitBundle\Bridge\InstanceSettings\DnsKitSettingsSection;
use Nowo\DnsKitBundle\Bridge\InstanceSettings\InstanceSettingsDnsKitSettingsProvider;
use Nowo\DnsKitBundle\Domain\Port\DnsAccessCheckerInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsActorResolverInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsAuditSinkInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsConnectionStoreInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsEventPublisherInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsIdGeneratorInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsKitSettingsProviderInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsProviderInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsSecretBoxInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsTenantGateInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsTenantResolverInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsWriteLogInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsWriteRunnerInterface;
use Nowo\DnsKitBundle\Infrastructure\Cloudflare\Backoff;
use Nowo\DnsKitBundle\Infrastructure\Cloudflare\CloudflareClient;
use Nowo\DnsKitBundle\Infrastructure\Cloudflare\CloudflareDnsProvider;
use Nowo\DnsKitBundle\Infrastructure\Dbal\ConnectionOnlyRegistry;
use Nowo\DnsKitBundle\Infrastructure\Dbal\DbalConnectionStore;
use Nowo\DnsKitBundle\Infrastructure\Dbal\DbalWriteLog;
use Nowo\DnsKitBundle\Infrastructure\Dbal\DbalWriteRunner;
use Nowo\DnsKitBundle\Infrastructure\Dbal\TableNames;
use Nowo\DnsKitBundle\Infrastructure\Doctrine\SchemaMetadataListener;
use Nowo\DnsKitBundle\Infrastructure\Secret\SodiumDnsSecretBox;
use Nowo\DnsKitBundle\Infrastructure\Support\AlwaysEnabledDnsTenantGate;
use Nowo\DnsKitBundle\Infrastructure\Support\ConfiguredDnsKitSettingsProvider;
use Nowo\DnsKitBundle\Infrastructure\Support\PsrLogDnsAuditSink;
use Nowo\DnsKitBundle\Infrastructure\Support\SingleTenantResolver;
use Nowo\DnsKitBundle\Infrastructure\Support\SymfonyDnsEventPublisher;
use Nowo\DnsKitBundle\Infrastructure\Support\UuidV7IdGenerator;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Command\CommandSupport;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Command\ConnectionAddCommand;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Command\ConnectionCheckCommand;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Command\ConnectionListCommand;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Command\ConnectionRemoveCommand;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Command\SchemaCheckCommand;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Command\SecretsRotateCommand;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Command\ZonesListCommand;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Security\AllowAllDnsAccessChecker;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Security\ConfigurableDnsAccessChecker;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Security\SecurityActorResolver;
use Nowo\DoctrineEncryptBundle\Encryptors\EncryptorRegistryInterface;
use Nowo\InstanceSettingsBundle\Settings\InstanceSettingsInterface;
use Nowo\OutboundUrlGuardBundle\Dns\HostnameDnsLookup;
use Nowo\OutboundUrlGuardBundle\Guard\OutboundUrlGuard;
use Nowo\TransactionDoctrine\DoctrineTransactionRunner;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnit;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnitPolicy;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\HttpClient;

use function interface_exists;
use function is_array;
use function is_string;
use function sprintf;

/**
 * Registers the kit's services from the processed configuration (contract sections 7, 8, 14, 15). Optional
 * collaborators (logger, dispatcher, token storage, role hierarchy, AuditKit, DoctrineEncrypt, Instance Settings) are
 * wired only when present. The host overrides a port by aliasing its interface (or with the matching `*_resolver`,
 * `gate`, `settings_provider`, `secrets.box`, `audit.sink`, `security.access_checker` keys).
 */
final class ServiceDefinitions
{
    /** Service and parameter prefix. */
    public const P = 'nowo_dns_kit.';

    /** Tag of the provider adapters. */
    public const PROVIDER_TAG = 'nowo_dns_kit.provider';

    /** The commands. */
    private const COMMANDS = [
        ConnectionAddCommand::class    => 'nowo:dns-kit:connection:add',
        ConnectionCheckCommand::class  => 'nowo:dns-kit:connection:check',
        ConnectionListCommand::class   => 'nowo:dns-kit:connection:list',
        ConnectionRemoveCommand::class => 'nowo:dns-kit:connection:remove',
        ZonesListCommand::class        => 'nowo:dns-kit:zones:list',
        SecretsRotateCommand::class    => 'nowo:dns-kit:secrets:rotate',
        SchemaCheckCommand::class      => 'nowo:dns-kit:schema-check',
    ];

    /**
     * Registers the services.
     *
     * @param array<string, mixed> $config the processed configuration
     *
     * @throws InvalidArgumentException when an option needs a missing package or a secret box is not configured
     */
    public static function register(ContainerBuilder $container, array $config): void
    {
        /** @var array{doctrine: array{entity_manager: ?string, table_prefix: string, mapping: string}, providers: array{cloudflare: array{enabled: bool}}, gate: ?string, tenant_resolver: ?string, actor_resolver: ?string, settings_provider: ?string, instance_settings: array{enabled: bool}, audit: array{fail_mode: mixed, sink: ?string, auditkit: bool, log_level: string}, secrets: array{box: ?string, keys: mixed, current_key_id: ?string, doctrine_encrypt: array{profile: ?string, key_id: string, allow_custom: bool, previous: array<string, ?string>}}, outbound: array<string, mixed>, limits: array{max_connections_per_tenant: mixed}, zone_delete: array{require_no_records: mixed}, security: array{access_roles: list<string>, access_checker: ?string, allow_unauthenticated: bool, dashboard_roles: list<string>, manage_roles: list<string>, settings_roles: list<string>}} $config */
        $logger = new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $clock  = new Reference('clock');

        $container->registerForAutoconfiguration(DnsProviderInterface::class)->addTag(self::PROVIDER_TAG);
        $container->setDefinition(ProviderRegistry::class, new Definition(ProviderRegistry::class, [new TaggedIteratorArgument(self::PROVIDER_TAG)]))->setPublic(true);
        $container->setDefinition(UuidV7IdGenerator::class, new Definition(UuidV7IdGenerator::class));
        $container->setAlias(DnsIdGeneratorInterface::class, UuidV7IdGenerator::class);
        $container->setDefinition(SymfonyDnsEventPublisher::class, new Definition(SymfonyDnsEventPublisher::class, [new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE)]));
        $container->setAlias(DnsEventPublisherInterface::class, SymfonyDnsEventPublisher::class);

        self::settings($container, $config);
        self::storage($container, $config['doctrine'], $logger, $clock);
        self::secrets($container, $config['secrets']);
        self::ports($container, $config, $logger);
        $backoff = $config['outbound']['backoff'] ?? 'auto';
        self::cloudflare($container, $config['providers']['cloudflare']['enabled'], $clock, match ($backoff) {
            'always' => true,
            'never'  => false,
            default  => null,
        });
        self::services($container, $logger, $clock);
        self::commands($container);
    }

    /**
     * The settings port: this configuration, Instance Settings over it, or the host's provider.
     *
     * @param array<string, mixed> $config
     *
     * @throws InvalidArgumentException
     */
    private static function settings(ContainerBuilder $container, array $config): void
    {
        /** @var array{settings_provider: ?string, instance_settings: array{enabled: bool}, audit: array{fail_mode: mixed}, outbound: array<string, mixed>, limits: array{max_connections_per_tenant: mixed}, zone_delete: array{require_no_records: mixed}} $config */
        $values = [];
        foreach ($config['outbound'] as $key => $value) {
            if ($key !== 'backoff') {
                $values['outbound.' . $key] = $value;
            }
        }
        $values['limits.max_connections_per_tenant'] = $config['limits']['max_connections_per_tenant'];
        $values['zone_delete.require_no_records']    = $config['zone_delete']['require_no_records'];
        $values['audit.fail_mode']                   = $config['audit']['fail_mode'];
        $container->setDefinition(ConfiguredDnsKitSettingsProvider::class, new Definition(ConfiguredDnsKitSettingsProvider::class, [$values]));

        $provider = ConfiguredDnsKitSettingsProvider::class;
        if ($config['instance_settings']['enabled']) {
            Requirement::check(interface_exists(InstanceSettingsInterface::class), 'nowo_dns_kit.instance_settings.enabled needs nowo-tech/instance-settings-bundle ^1.25.');
            $container->setDefinition(InstanceSettingsDnsKitSettingsProvider::class, new Definition(InstanceSettingsDnsKitSettingsProvider::class, [new Reference(InstanceSettingsInterface::class), new Reference(ConfiguredDnsKitSettingsProvider::class)]));
            $bundles = $container->hasParameter('kernel.bundles') ? $container->getParameter('kernel.bundles') : [];
            if (is_array($bundles) && isset($bundles['NowoInstanceSettingsBundle'])) {
                $container->setDefinition(DnsKitSettingsSection::class, new Definition(DnsKitSettingsSection::class, [new Reference(ConfiguredDnsKitSettingsProvider::class)]))->addTag('nowo_instance_settings.section');
            }
            $provider = InstanceSettingsDnsKitSettingsProvider::class;
        }
        $container->setAlias(DnsKitSettingsProviderInterface::class, $config['settings_provider'] ?? $provider)->setPublic(true);
    }

    /**
     * Entity manager, connection, tables, stores, write unit, mapping listener.
     *
     * @param array{entity_manager: ?string, table_prefix: string, mapping: string} $doctrine
     */
    private static function storage(ContainerBuilder $container, array $doctrine, Reference $logger, Reference $clock): void
    {
        $p       = self::P;
        $manager = $doctrine['entity_manager'];
        $container->setAlias($p . 'entity_manager', is_string($manager) && $manager !== '' ? sprintf('doctrine.orm.%s_entity_manager', $manager) : 'doctrine.orm.entity_manager');
        $container->setDefinition($p . 'connection', (new Definition('Doctrine\DBAL\Connection'))->setFactory([new Reference($p . 'entity_manager'), 'getConnection']));
        $connection = new Reference($p . 'connection');
        $container->setDefinition(TableNames::class, new Definition(TableNames::class, [$doctrine['table_prefix']]));
        $container->setDefinition(DbalConnectionStore::class, new Definition(DbalConnectionStore::class, [$connection, new Reference(TableNames::class)]));
        $container->setAlias(DnsConnectionStoreInterface::class, DbalConnectionStore::class);
        $container->setDefinition(DbalWriteLog::class, new Definition(DbalWriteLog::class, [$connection, new Reference(TableNames::class)]));
        $container->setAlias(DnsWriteLogInterface::class, DbalWriteLog::class);
        $container->setDefinition($p . 'write_unit', (new Definition(WriteUnit::class, [
            new Definition(ConnectionOnlyRegistry::class, [$connection]),
            new Definition(WriteUnitPolicy::class),
            null,
            $clock,
            $logger,
            null,
            new Reference('nowo_transaction_doctrine.commit_ledger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]))->addTag('monolog.logger', ['channel' => 'dns_kit']));
        $container->setDefinition(DbalWriteRunner::class, new Definition(DbalWriteRunner::class, [
            new Reference($p . 'write_unit'),
            (new Definition(DoctrineTransactionRunner::class))->setFactory([DoctrineTransactionRunner::class, 'forConnection'])->setArguments([$connection, 1, $logger]),
            $connection,
        ]));
        $container->setAlias(DnsWriteRunnerInterface::class, DbalWriteRunner::class)->setPublic(true);
        $container->setDefinition(SchemaMetadataListener::class, (new Definition(SchemaMetadataListener::class, [$doctrine['table_prefix']]))
            ->addTag('doctrine.event_listener', ['event' => 'loadClassMetadata']));
    }

    /**
     * The secret box: sodium with the environment keys (default), the DoctrineEncrypt bridge, or the host's box.
     *
     * @param array{box: ?string, keys: mixed, current_key_id: ?string, doctrine_encrypt: array{profile: ?string, key_id: string, allow_custom: bool, previous: array<string, ?string>}} $secrets
     *
     * @throws InvalidArgumentException
     */
    private static function secrets(ContainerBuilder $container, array $secrets): void
    {
        $box = $secrets['box'];
        if ($box === null) {
            // ZFN-I4: in production the root keys come from the environment only (an %env()% value), never a literal
            // map that would sit in the compiled container.
            Requirement::check(!is_array($secrets['keys']) || $secrets['keys'] === [] || !$container->hasParameter('kernel.environment') || $container->getParameter('kernel.environment') !== 'prod', 'nowo_dns_kit.secrets.keys must come from the environment in production (\'%env(json:NOWO_DNS_KIT_KEYS)%\'), never a literal map.');
            Requirement::check($secrets['keys'] !== [] && $secrets['current_key_id'] !== null, 'nowo_dns_kit.secrets needs keys (key id => base64 of 32 bytes, from the environment) and current_key_id, or secrets.box (contract section 7.3: no box, no connection store).');
            $container->setDefinition(SodiumDnsSecretBox::class, (new Definition(SodiumDnsSecretBox::class))->setFactory([SodiumDnsSecretBox::class, 'fromBase64'])->setArguments([$secrets['keys'], $secrets['current_key_id']]));
            $box = SodiumDnsSecretBox::class;
        } elseif ($box === 'doctrine_encrypt') {
            Requirement::check(interface_exists(EncryptorRegistryInterface::class), 'nowo_dns_kit.secrets.box: doctrine_encrypt needs nowo-tech/doctrine-encrypt-bundle ^2.15.');
            $encrypt = $secrets['doctrine_encrypt'];
            $container->setDefinition(DoctrineEncryptDnsSecretBox::class, new Definition(DoctrineEncryptDnsSecretBox::class, [new Reference(EncryptorRegistryInterface::class), $encrypt['profile'], $encrypt['allow_custom'], $encrypt['key_id'], $encrypt['previous']]));
            $box = DoctrineEncryptDnsSecretBox::class;
        }
        $container->setAlias(DnsSecretBoxInterface::class, $box)->setPublic(true);
    }

    /**
     * Gate, resolvers, access checker, guard, audit sink.
     *
     * @param array<string, mixed> $config
     */
    private static function ports(ContainerBuilder $container, array $config, Reference $logger): void
    {
        /** @var array{gate: ?string, tenant_resolver: ?string, actor_resolver: ?string, audit: array{sink: ?string, auditkit: bool, log_level: string}, security: array{access_roles: list<string>, access_checker: ?string, dashboard_roles: list<string>, manage_roles: list<string>, settings_roles: list<string>}} $config */
        $tokens = new Reference('security.token_storage', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $container->setDefinition(AlwaysEnabledDnsTenantGate::class, new Definition(AlwaysEnabledDnsTenantGate::class));
        $container->setAlias(DnsTenantGateInterface::class, $config['gate'] ?? AlwaysEnabledDnsTenantGate::class)->setPublic(true);
        $container->setDefinition(SingleTenantResolver::class, new Definition(SingleTenantResolver::class));
        $container->setAlias(DnsTenantResolverInterface::class, $config['tenant_resolver'] ?? SingleTenantResolver::class)->setPublic(true);
        $container->setDefinition(SecurityActorResolver::class, new Definition(SecurityActorResolver::class, [$tokens]));
        $container->setAlias(DnsActorResolverInterface::class, $config['actor_resolver'] ?? SecurityActorResolver::class)->setPublic(true);

        $security = $config['security'];
        $container->setDefinition(ConfigurableDnsAccessChecker::class, new Definition(ConfigurableDnsAccessChecker::class, [
            $security['access_roles'],
            ['dashboard' => $security['dashboard_roles'], 'manage' => $security['manage_roles'], 'settings' => $security['settings_roles']],
            $tokens,
            new Reference('security.role_hierarchy', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]));
        $container->setDefinition(AllowAllDnsAccessChecker::class, new Definition(AllowAllDnsAccessChecker::class));
        $checker = match ($security['access_checker']) {
            null        => ConfigurableDnsAccessChecker::class,
            'allow_all' => AllowAllDnsAccessChecker::class,
            default     => $security['access_checker'],
        };
        $container->setAlias(DnsAccessCheckerInterface::class, $checker)->setPublic(true);
        $container->setDefinition(DnsKitGuard::class, new Definition(DnsKitGuard::class, [new Reference(DnsTenantGateInterface::class), new Reference(DnsAccessCheckerInterface::class)]));

        $audit = $config['audit'];
        $container->setDefinition(PsrLogDnsAuditSink::class, (new Definition(PsrLogDnsAuditSink::class, [$logger, $audit['log_level']]))->addTag('monolog.logger', ['channel' => 'dns_kit']));
        $container->setAlias(DnsAuditSinkInterface::class, $audit['sink'] ?? PsrLogDnsAuditSink::class)->setPublic(true);
        if ($audit['sink'] === null && $audit['auditkit'] && interface_exists('Nowo\AuditKitBundle\ActionLog\ActionLogRecorderInterface')) {
            // Switched on by DnsKitPass only when the AuditKit recorder service really exists.
            $container->setDefinition(AuditKitDnsAuditSink::class, new Definition(AuditKitDnsAuditSink::class, [new Reference('Nowo\AuditKitBundle\ActionLog\ActionLogRecorderInterface')]));
        }
    }

    /**
     * The Cloudflare adapter: its own HTTP client (no logger, not traced by the profiler), OutboundUrlGuard with
     * private addresses never allowed, and the constant base URL.
     */
    private static function cloudflare(ContainerBuilder $container, bool $enabled, Reference $clock, ?bool $canWait): void
    {
        $p = self::P;
        $container->setDefinition($p . 'http_client', (new Definition('Symfony\Contracts\HttpClient\HttpClientInterface'))->setFactory([HttpClient::class, 'create'])->setArguments([[]]));
        $container->setDefinition($p . 'dns_lookup', new Definition(HostnameDnsLookup::class));
        $container->setDefinition($p . 'outbound_guard', new Definition(OutboundUrlGuard::class, [false, true, new Reference($p . 'dns_lookup')]));
        $container->setDefinition(Backoff::class, new Definition(Backoff::class, [$canWait, $clock]));
        $container->setDefinition(CloudflareClient::class, new Definition(CloudflareClient::class, [
            new Reference($p . 'http_client'),
            new Reference($p . 'outbound_guard'),
            new Reference(DnsKitSettingsProviderInterface::class),
            new Reference(Backoff::class),
        ]));
        if ($enabled) {
            $container->setDefinition(CloudflareDnsProvider::class, (new Definition(CloudflareDnsProvider::class, [new Reference(CloudflareClient::class), $clock]))->addTag(self::PROVIDER_TAG));
        }
    }

    /**
     * The application services.
     */
    private static function services(ContainerBuilder $container, Reference $logger, Reference $clock): void
    {
        $runner   = new Reference(DnsWriteRunnerInterface::class);
        $store    = new Reference(DnsConnectionStoreInterface::class);
        $settings = new Reference(DnsKitSettingsProviderInterface::class);
        $guard    = new Reference(DnsKitGuard::class);
        $registry = new Reference(ProviderRegistry::class);
        $container->setDefinition(ConnectionAccess::class, new Definition(ConnectionAccess::class, [$store, new Reference(DnsSecretBoxInterface::class), $runner, $clock]));
        $container->setDefinition(DnsWriteExecutor::class, (new Definition(DnsWriteExecutor::class, [
            $runner,
            new Reference(DnsWriteLogInterface::class),
            $store,
            new Reference(DnsEventPublisherInterface::class),
            new Reference(DnsAuditSinkInterface::class),
            $settings,
            new Reference(DnsIdGeneratorInterface::class),
            $clock,
            $logger,
        ]))->addTag('monolog.logger', ['channel' => 'dns_kit']));
        $writes = new Reference(DnsWriteExecutor::class);
        $access = new Reference(ConnectionAccess::class);
        $container->setDefinition(DnsConnectionService::class, new Definition(DnsConnectionService::class, [
            $guard, $registry, $store, $access, new Reference(DnsSecretBoxInterface::class), $runner, $writes, $settings, new Reference(DnsIdGeneratorInterface::class), $clock,
        ]));
        $container->setAlias(DnsConnectionServiceInterface::class, DnsConnectionService::class)->setPublic(true);
        $container->setDefinition(DnsZoneService::class, new Definition(DnsZoneService::class, [$guard, $registry, $access, $writes, $settings, $clock]));
        $container->setAlias(DnsZoneServiceInterface::class, DnsZoneService::class)->setPublic(true);
        $container->setDefinition(DnsRecordService::class, new Definition(DnsRecordService::class, [$guard, $registry, $access, $writes, $clock]));
        $container->setAlias(DnsRecordServiceInterface::class, DnsRecordService::class)->setPublic(true);
        $container->setDefinition(SecretRotation::class, new Definition(SecretRotation::class, [$store, new Reference(DnsSecretBoxInterface::class), $runner, $clock]));
    }

    /**
     * The console commands.
     */
    private static function commands(ContainerBuilder $container): void
    {
        $container->setDefinition(CommandSupport::class, new Definition(CommandSupport::class, [new Reference(DnsTenantResolverInterface::class)]));
        foreach (self::COMMANDS as $class => $name) {
            $arguments = match ($class) {
                ZonesListCommand::class     => [new Reference(DnsZoneServiceInterface::class), new Reference(CommandSupport::class)],
                SecretsRotateCommand::class => [new Reference(SecretRotation::class)],
                SchemaCheckCommand::class   => [new Reference(self::P . 'connection'), new Reference(TableNames::class)],
                default                     => [new Reference(DnsConnectionServiceInterface::class), new Reference(CommandSupport::class)],
            };
            $container->setDefinition($class, (new Definition($class, $arguments))->addTag('console.command', ['command' => $name]));
        }
    }
}

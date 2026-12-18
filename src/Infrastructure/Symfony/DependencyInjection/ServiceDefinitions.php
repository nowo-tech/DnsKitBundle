<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\DependencyInjection;

use Nowo\DnsKitBundle\Application\ConnectionAccess;
use Nowo\DnsKitBundle\Application\DnsConnectionService;
use Nowo\DnsKitBundle\Application\DnsConnectionServiceInterface;
use Nowo\DnsKitBundle\Application\DnsKitGuard;
use Nowo\DnsKitBundle\Application\DnsRecordService;
use Nowo\DnsKitBundle\Application\DnsRecordServiceInterface;
use Nowo\DnsKitBundle\Application\DnsSnapshotMaintenance;
use Nowo\DnsKitBundle\Application\DnsSnapshotReader;
use Nowo\DnsKitBundle\Application\DnsSnapshotReaderInterface;
use Nowo\DnsKitBundle\Application\DnsSnapshotRefresher;
use Nowo\DnsKitBundle\Application\DnsSnapshotRefresherInterface;
use Nowo\DnsKitBundle\Application\DnsWriteExecutor;
use Nowo\DnsKitBundle\Application\DnsZoneService;
use Nowo\DnsKitBundle\Application\DnsZoneServiceInterface;
use Nowo\DnsKitBundle\Application\ProviderRegistry;
use Nowo\DnsKitBundle\Application\SecretRotation;
use Nowo\DnsKitBundle\Bridge\AuditKit\AuditKitDnsAuditSink;
use Nowo\DnsKitBundle\Bridge\DoctrineEncrypt\DoctrineEncryptDnsSecretBox;
use Nowo\DnsKitBundle\Bridge\InstanceSettings\DnsKitSettingsSection;
use Nowo\DnsKitBundle\Bridge\InstanceSettings\InstanceSettingsDnsKitSettingsProvider;
use Nowo\DnsKitBundle\Bridge\Messenger\MessengerDnsConnectionPurgeQueue;
use Nowo\DnsKitBundle\Bridge\Messenger\MessengerDnsRefreshQueue;
use Nowo\DnsKitBundle\Bridge\Messenger\PurgeDnsConnection;
use Nowo\DnsKitBundle\Bridge\Messenger\PurgeDnsConnectionHandler;
use Nowo\DnsKitBundle\Bridge\Messenger\RefreshDnsConnection;
use Nowo\DnsKitBundle\Bridge\Messenger\RefreshDnsConnectionHandler;
use Nowo\DnsKitBundle\Bridge\Scheduler\DnsKitScheduleProvider;
use Nowo\DnsKitBundle\Bridge\Scheduler\RefreshAllDnsConnections;
use Nowo\DnsKitBundle\Bridge\Scheduler\RefreshAllDnsConnectionsHandler;
use Nowo\DnsKitBundle\Domain\Port\DnsAccessCheckerInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsActorResolverInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsAuditSinkInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsConnectionPurgeQueueInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsConnectionStoreInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsDataEraserInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsEventPublisherInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsIdGeneratorInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsKitSettingsProviderInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsProviderInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsRefreshQueueInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsSecretBoxInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsSleeperInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsSnapshotStoreInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsTenantGateInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsTenantResolverInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsWriteLogInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsWriteRunnerInterface;
use Nowo\DnsKitBundle\Infrastructure\Cloudflare\Backoff;
use Nowo\DnsKitBundle\Infrastructure\Cloudflare\CloudflareClient;
use Nowo\DnsKitBundle\Infrastructure\Cloudflare\CloudflareDnsProvider;
use Nowo\DnsKitBundle\Infrastructure\Dbal\ConnectionOnlyRegistry;
use Nowo\DnsKitBundle\Infrastructure\Dbal\DbalConnectionStore;
use Nowo\DnsKitBundle\Infrastructure\Dbal\DbalDataEraser;
use Nowo\DnsKitBundle\Infrastructure\Dbal\DbalSnapshotStore;
use Nowo\DnsKitBundle\Infrastructure\Dbal\DbalWriteLog;
use Nowo\DnsKitBundle\Infrastructure\Dbal\DbalWriteRunner;
use Nowo\DnsKitBundle\Infrastructure\Dbal\TableNames;
use Nowo\DnsKitBundle\Infrastructure\Doctrine\SchemaMetadataListener;
use Nowo\DnsKitBundle\Infrastructure\Secret\SodiumDnsSecretBox;
use Nowo\DnsKitBundle\Infrastructure\Support\AlwaysEnabledDnsTenantGate;
use Nowo\DnsKitBundle\Infrastructure\Support\ClockDnsSleeper;
use Nowo\DnsKitBundle\Infrastructure\Support\ConfiguredDnsKitSettingsProvider;
use Nowo\DnsKitBundle\Infrastructure\Support\DeferredDnsConnectionPurgeQueue;
use Nowo\DnsKitBundle\Infrastructure\Support\DeferredDnsRefreshQueue;
use Nowo\DnsKitBundle\Infrastructure\Support\PsrLogDnsAuditSink;
use Nowo\DnsKitBundle\Infrastructure\Support\SingleTenantResolver;
use Nowo\DnsKitBundle\Infrastructure\Support\SymfonyDnsEventPublisher;
use Nowo\DnsKitBundle\Infrastructure\Support\UuidV7IdGenerator;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Command\CommandSupport;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Command\ConnectionAddCommand;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Command\ConnectionCheckCommand;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Command\ConnectionListCommand;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Command\ConnectionPurgeCommand;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Command\ConnectionRemoveCommand;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Command\RefreshCommand;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Command\SchemaCheckCommand;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Command\SecretsRotateCommand;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Command\SnapshotPurgeCommand;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Command\TenantEraseCommand;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Command\ZonesListCommand;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Controller\DnsKitController;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Routing\DnsKitRouteLoader;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Security\AllowAllDnsAccessChecker;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Security\ConfigurableDnsAccessChecker;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Security\EventDnsAccessChecker;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Security\SecurityActorResolver;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Ui\DnsKitPages;
use Nowo\DoctrineEncryptBundle\Encryptors\EncryptorRegistryInterface;
use Nowo\InstanceSettingsBundle\Settings\InstanceSettingsInterface;
use Nowo\OutboundUrlGuardBundle\Dns\HostnameDnsLookup;
use Nowo\OutboundUrlGuardBundle\Guard\OutboundUrlGuard;
use Nowo\TransactionDoctrine\DoctrineTransactionRunner;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnit;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnitPolicy;
use Nowo\UiKitBundle\View\ListPage;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

use function class_exists;
use function interface_exists;
use function is_array;
use function is_string;
use function sprintf;

/**
 * Registers the kit's services from the processed configuration (contract sections 7, 8, 9, 14, 15, 16). Optional
 * collaborators (logger, dispatcher, token storage, role hierarchy, AuditKit, DoctrineEncrypt, Instance Settings,
 * Messenger, Scheduler, Twig / Form / UiKit for the pages) are wired only when present or enabled; an enabled option
 * whose package is missing fails the build with the package to install. The host overrides a port by aliasing its interface (or with the matching `*_resolver`,
 * `gate`, `settings_provider`, `secrets.box`, `audit.sink`, `security.access_checker` keys).
 */
final class ServiceDefinitions
{
    /** Service and parameter prefix. */
    public const P = 'nowo_dns_kit.';

    /** The HTTP client service the Cloudflare adapter sends through (0.3.1: documented, decoratable). */
    public const HTTP_CLIENT = 'nowo_dns_kit.http_client';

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
        ConnectionPurgeCommand::class  => 'nowo:dns-kit:connection:purge',
        TenantEraseCommand::class      => 'nowo:dns-kit:tenant:erase',
    ];

    /** The snapshot commands (`snapshot.enabled`). */
    private const SNAPSHOT_COMMANDS = [
        RefreshCommand::class       => 'nowo:dns-kit:refresh',
        SnapshotPurgeCommand::class => 'nowo:dns-kit:snapshot:purge',
    ];

    /** Service id of the checker the guard asks (the configured one behind the access-check events). */
    public const GUARD_CHECKER = self::P . 'guard_checker';

    /** Service id of the refresh queue chosen by `refresh.queue: auto` (set by the pass). */
    public const QUEUE_AUTO = self::P . 'refresh_queue.auto';

    /** Service id of the connection purge queue chosen by `refresh.queue: auto` (set by the pass). */
    public const PURGE_AUTO = self::P . 'purge_queue.auto';

    /**
     * Registers the services.
     *
     * @param array<string, mixed> $config the processed configuration
     *
     * @throws InvalidArgumentException when an option needs a missing package or a secret box is not configured
     */
    public static function register(ContainerBuilder $container, array $config): void
    {
        /** @var array{snapshot: array{enabled: bool}, refresh: array{queue: string, scheduler: array{enabled: bool, cron: string}}, ui: array{enabled: bool, path_prefix: string, layout: ?string}, security: array{allow_unauthenticated: bool}, doctrine: array{entity_manager: ?string, table_prefix: string, mapping: string}, providers: array{cloudflare: array{enabled: bool, http_client: ?string}}, gate: ?string, tenant_resolver: ?string, actor_resolver: ?string, settings_provider: ?string, instance_settings: array{enabled: bool}, audit: array{fail_mode: mixed, sink: ?string, auditkit: bool, log_level: string}, secrets: array{box: ?string, keys: mixed, current_key_id: ?string, doctrine_encrypt: array{profile: ?string, key_id: string, allow_custom: bool, previous: array<string, ?string>}}, outbound: array<string, mixed>, limits: array{max_connections_per_tenant: mixed}, zone_delete: array{require_no_records: mixed}, security: array{access_roles: list<string>, access_checker: ?string, allow_unauthenticated: bool, dashboard_roles: list<string>, manage_roles: list<string>, settings_roles: list<string>}} $config */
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
        self::cloudflare($container, $config['providers']['cloudflare']['enabled'], $config['providers']['cloudflare']['http_client'] ?? null, $clock, match ($backoff) {
            'always' => true,
            'never'  => false,
            default  => null,
        });
        $snapshot = $config['snapshot']['enabled'];
        self::snapshot($container, $config, $logger, $clock);
        self::services($container, $logger, $clock, $snapshot);
        self::commands($container, $snapshot);
        self::ui($container, $config['ui'], $config['security']['allow_unauthenticated'], $clock);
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
        /** @var array{settings_provider: ?string, instance_settings: array{enabled: bool}, audit: array{fail_mode: mixed}, outbound: array<string, mixed>, limits: array<string, mixed>, zone_delete: array{require_no_records: mixed}, snapshot: array{tombstone_days: mixed, stale_after_hours: mixed}, refresh: array{debounce_seconds: mixed, lease_seconds: mixed}} $config */
        $values = [];
        foreach ($config['outbound'] as $key => $value) {
            if ($key !== 'backoff') {
                $values['outbound.' . $key] = $value;
            }
        }
        foreach ($config['limits'] as $key => $value) {
            $values['limits.' . $key] = $value;
        }
        $values['snapshot.tombstone_days']        = $config['snapshot']['tombstone_days'];
        $values['snapshot.stale_after_hours']     = $config['snapshot']['stale_after_hours'];
        $values['refresh.debounce_seconds']       = $config['refresh']['debounce_seconds'];
        $values['refresh.lease_seconds']          = $config['refresh']['lease_seconds'];
        $values['zone_delete.require_no_records'] = $config['zone_delete']['require_no_records'];
        $values['audit.fail_mode']                = $config['audit']['fail_mode'];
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
        // 0.2.0: the guard asks the configured checker through the access-check events (a listener may grant or deny
        // one connection, zone or record; without listeners the answer is the checker's). Without an event
        // dispatcher DnsKitPass points the guard at the checker itself.
        $container->setDefinition(self::GUARD_CHECKER, new Definition(EventDnsAccessChecker::class, [new Reference(DnsAccessCheckerInterface::class), new Reference('event_dispatcher')]));
        $container->setDefinition(DnsKitGuard::class, new Definition(DnsKitGuard::class, [new Reference(DnsTenantGateInterface::class), new Reference(self::GUARD_CHECKER)]));

        $audit = $config['audit'];
        $container->setDefinition(PsrLogDnsAuditSink::class, (new Definition(PsrLogDnsAuditSink::class, [$logger, $audit['log_level']]))->addTag('monolog.logger', ['channel' => 'dns_kit']));
        $container->setAlias(DnsAuditSinkInterface::class, $audit['sink'] ?? PsrLogDnsAuditSink::class)->setPublic(true);
        if ($audit['sink'] === null && $audit['auditkit'] && interface_exists('Nowo\AuditKitBundle\ActionLog\ActionLogRecorderInterface')) {
            // Switched on by DnsKitPass only when the AuditKit recorder service really exists.
            $container->setDefinition(AuditKitDnsAuditSink::class, new Definition(AuditKitDnsAuditSink::class, [new Reference('Nowo\AuditKitBundle\ActionLog\ActionLogRecorderInterface')]));
        }
    }

    /**
     * The Cloudflare adapter: the HTTP client service {@see self::HTTP_CLIENT} (by default its own client, no logger,
     * not traced by the profiler; 0.3.1: an alias of `providers.cloudflare.http_client` when set, and decoratable
     * either way, so a host can log or trace the calls), OutboundUrlGuard with private addresses never allowed, and
     * the constant base URL.
     */
    private static function cloudflare(ContainerBuilder $container, bool $enabled, ?string $httpClient, Reference $clock, ?bool $canWait): void
    {
        $p = self::P;
        if ($httpClient !== null && $httpClient !== '') {
            $container->setAlias(self::HTTP_CLIENT, $httpClient);
        } else {
            $container->setDefinition(self::HTTP_CLIENT, (new Definition('Symfony\Contracts\HttpClient\HttpClientInterface'))->setFactory([HttpClient::class, 'create'])->setArguments([[]]));
        }
        $container->setDefinition($p . 'dns_lookup', new Definition(HostnameDnsLookup::class));
        $container->setDefinition($p . 'outbound_guard', new Definition(OutboundUrlGuard::class, [false, true, new Reference($p . 'dns_lookup')]));
        $container->setDefinition(Backoff::class, new Definition(Backoff::class, [$canWait, $clock]));
        $container->setDefinition(CloudflareClient::class, new Definition(CloudflareClient::class, [
            new Reference(self::HTTP_CLIENT),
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
    private static function services(ContainerBuilder $container, Reference $logger, Reference $clock, bool $snapshot): void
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
        $writes        = new Reference(DnsWriteExecutor::class);
        $access        = new Reference(ConnectionAccess::class);
        $snapshotStore = $snapshot ? new Reference(DnsSnapshotStoreInterface::class) : null;
        $refresher     = $snapshot ? new Reference(DnsSnapshotRefresher::class) : null;
        $container->setDefinition(DbalDataEraser::class, new Definition(DbalDataEraser::class, [new Reference(self::P . 'connection'), new Reference(TableNames::class), $snapshot]));
        $container->setAlias(DnsDataEraserInterface::class, DbalDataEraser::class);
        $container->setDefinition(DnsSnapshotMaintenance::class, new Definition(DnsSnapshotMaintenance::class, [new Reference(DnsDataEraserInterface::class), $runner, $settings, $clock, $snapshotStore]));
        $container->setDefinition(DnsConnectionService::class, (new Definition(DnsConnectionService::class, [
            $guard, $registry, $store, $access, new Reference(DnsSecretBoxInterface::class), $runner, $writes, $settings, new Reference(DnsIdGeneratorInterface::class), $clock,
            $snapshot ? new Reference(DnsDataEraserInterface::class) : null, $snapshot ? new Reference(DnsConnectionPurgeQueueInterface::class) : null, $logger,
        ]))->addTag('monolog.logger', ['channel' => 'dns_kit']));
        $container->setAlias(DnsConnectionServiceInterface::class, DnsConnectionService::class)->setPublic(true);
        $container->setDefinition(DnsZoneService::class, new Definition(DnsZoneService::class, [$guard, $registry, $access, $writes, $settings, $clock, $snapshotStore, $refresher]));
        $container->setAlias(DnsZoneServiceInterface::class, DnsZoneService::class)->setPublic(true);
        $container->setDefinition(DnsRecordService::class, new Definition(DnsRecordService::class, [$guard, $registry, $access, $writes, $clock, $snapshotStore, $refresher]));
        $container->setAlias(DnsRecordServiceInterface::class, DnsRecordService::class)->setPublic(true);
        $container->setDefinition(SecretRotation::class, new Definition(SecretRotation::class, [$store, new Reference(DnsSecretBoxInterface::class), $runner, $clock]));
    }

    /**
     * The snapshot (0.2.0, `snapshot.enabled`): store, refresher, reader, refresh queue, Messenger handler, Scheduler
     * bridge.
     *
     * @param array<string, mixed> $config
     *
     * @throws InvalidArgumentException when an option needs a missing package
     */
    private static function snapshot(ContainerBuilder $container, array $config, Reference $logger, Reference $clock): void
    {
        /** @var array{snapshot: array{enabled: bool}, refresh: array{queue: string, scheduler: array{enabled: bool, cron: string}}} $config */
        if (!$config['snapshot']['enabled']) {
            return;
        }
        $p = self::P;
        $container->setDefinition(DbalSnapshotStore::class, new Definition(DbalSnapshotStore::class, [new Reference($p . 'connection'), new Reference(TableNames::class), new Reference(DnsIdGeneratorInterface::class)]));
        $container->setAlias(DnsSnapshotStoreInterface::class, DbalSnapshotStore::class)->setPublic(true);
        $container->setDefinition(ClockDnsSleeper::class, new Definition(ClockDnsSleeper::class, [$clock]));
        $container->setAlias(DnsSleeperInterface::class, ClockDnsSleeper::class);

        $container->setDefinition(DeferredDnsRefreshQueue::class, new Definition(DeferredDnsRefreshQueue::class));
        $container->setDefinition(DeferredDnsConnectionPurgeQueue::class, new Definition(DeferredDnsConnectionPurgeQueue::class));
        $messenger = interface_exists(MessageBusInterface::class);
        $queue     = $config['refresh']['queue'];
        if ($messenger) {
            $container->setDefinition(MessengerDnsRefreshQueue::class, new Definition(MessengerDnsRefreshQueue::class, [new Reference(MessageBusInterface::class)]));
            $container->setDefinition(MessengerDnsConnectionPurgeQueue::class, new Definition(MessengerDnsConnectionPurgeQueue::class, [new Reference(MessageBusInterface::class)]));
        }
        Requirement::check($queue !== 'messenger' || $messenger, 'nowo_dns_kit.refresh.queue: messenger needs symfony/messenger (composer require symfony/messenger) and framework.messenger.');
        // `auto`: DnsKitPass picks Messenger when a message bus service exists, else the deferred queue.
        $container->setAlias(DnsRefreshQueueInterface::class, match ($queue) {
            'messenger' => MessengerDnsRefreshQueue::class,
            'none'      => DeferredDnsRefreshQueue::class,
            default     => self::QUEUE_AUTO,
        })->setPublic(true);
        $container->setAlias(DnsConnectionPurgeQueueInterface::class, match ($queue) {
            'messenger' => MessengerDnsConnectionPurgeQueue::class,
            'none'      => DeferredDnsConnectionPurgeQueue::class,
            default     => self::PURGE_AUTO,
        });
        if ($queue === 'auto') {
            $container->setAlias(self::QUEUE_AUTO, DeferredDnsRefreshQueue::class);
            $container->setAlias(self::PURGE_AUTO, DeferredDnsConnectionPurgeQueue::class);
        }

        $container->setDefinition(DnsSnapshotRefresher::class, (new Definition(DnsSnapshotRefresher::class, [
            new Reference(DnsKitGuard::class),
            new Reference(ProviderRegistry::class),
            new Reference(ConnectionAccess::class),
            new Reference(DnsConnectionStoreInterface::class),
            new Reference(DnsSnapshotStoreInterface::class),
            new Reference(DnsWriteRunnerInterface::class),
            new Reference(DnsWriteExecutor::class),
            new Reference(DnsEventPublisherInterface::class),
            new Reference(DnsRefreshQueueInterface::class),
            new Reference(DnsKitSettingsProviderInterface::class),
            new Reference(DnsIdGeneratorInterface::class),
            new Reference(DnsSleeperInterface::class),
            $clock,
            $logger,
        ]))->addTag('monolog.logger', ['channel' => 'dns_kit']));
        $container->setAlias(DnsSnapshotRefresherInterface::class, DnsSnapshotRefresher::class)->setPublic(true);
        $container->setDefinition(DnsSnapshotReader::class, new Definition(DnsSnapshotReader::class, [new Reference(DnsKitGuard::class), new Reference(DnsSnapshotStoreInterface::class), new Reference(DnsConnectionStoreInterface::class), $clock]));
        $container->setAlias(DnsSnapshotReaderInterface::class, DnsSnapshotReader::class)->setPublic(true);

        if ($messenger) {
            // The handlers carry #[AsMessageHandler] (REQ-MSG-001); these definitions are not autoconfigured, so the tag is explicit.
            $container->setDefinition(PurgeDnsConnectionHandler::class, (new Definition(PurgeDnsConnectionHandler::class, [new Reference(DnsSnapshotMaintenance::class), $logger]))
                ->addTag('messenger.message_handler', ['handles' => PurgeDnsConnection::class])->addTag('monolog.logger', ['channel' => 'dns_kit']));
            $container->setDefinition(RefreshDnsConnectionHandler::class, (new Definition(RefreshDnsConnectionHandler::class, [new Reference(DnsSnapshotRefresherInterface::class), $logger]))
                ->addTag('messenger.message_handler', ['handles' => RefreshDnsConnection::class])->addTag('monolog.logger', ['channel' => 'dns_kit']));
        }
        $scheduler = $config['refresh']['scheduler'];
        if ($scheduler['enabled']) {
            Requirement::check($messenger && class_exists(RecurringMessage::class), 'nowo_dns_kit.refresh.scheduler.enabled needs symfony/scheduler and symfony/messenger (composer require symfony/scheduler symfony/messenger).');
            Requirement::check(class_exists('Cron\\CronExpression'), 'nowo_dns_kit.refresh.scheduler.enabled needs dragonmantank/cron-expression for the cron expression (composer require dragonmantank/cron-expression).');
            $container->setDefinition(DnsKitScheduleProvider::class, (new Definition(DnsKitScheduleProvider::class, [$scheduler['cron']]))->addTag('scheduler.schedule_provider', ['name' => DnsKitScheduleProvider::NAME]));
            $container->setDefinition(RefreshAllDnsConnectionsHandler::class, (new Definition(RefreshAllDnsConnectionsHandler::class, [new Reference(DnsSnapshotRefresher::class), new Reference(DnsSnapshotMaintenance::class), $logger]))
                ->addTag('messenger.message_handler', ['handles' => RefreshAllDnsConnections::class])->addTag('monolog.logger', ['channel' => 'dns_kit']));
        }
    }

    /**
     * The optional pages (0.2.0, `ui.enabled`): controller, page factory, route loader (always registered: with the
     * pages off it loads no route).
     *
     * @param array{enabled: bool, path_prefix: string, layout: ?string} $ui
     *
     * @throws InvalidArgumentException when a package the pages need is missing
     */
    private static function ui(ContainerBuilder $container, array $ui, bool $allowUnauthenticated, Reference $clock): void
    {
        $container->setDefinition(DnsKitRouteLoader::class, (new Definition(DnsKitRouteLoader::class, [$ui['enabled'], $ui['path_prefix'], '%kernel.environment%']))->addTag('routing.loader'));
        if (!$ui['enabled']) {
            return;
        }
        Requirement::check(class_exists(Environment::class) && interface_exists(FormFactoryInterface::class) && interface_exists(CsrfTokenManagerInterface::class), 'nowo_dns_kit.ui.enabled needs symfony/twig-bundle, symfony/form and symfony/security-csrf.');
        Requirement::check(class_exists(ListPage::class), 'nowo_dns_kit.ui.enabled needs nowo-tech/ui-kit-bundle ^2.77 (composer require nowo-tech/ui-kit-bundle).');
        $container->setDefinition(DnsKitPages::class, new Definition(DnsKitPages::class, [new Reference('router'), $ui['layout']]));
        $container->setDefinition(DnsKitController::class, (new Definition(DnsKitController::class, [
            new Reference(DnsConnectionServiceInterface::class),
            new Reference(DnsSnapshotReaderInterface::class),
            new Reference(DnsSnapshotRefresherInterface::class),
            new Reference(DnsKitGuard::class),
            new Reference(DnsTenantResolverInterface::class),
            new Reference(DnsActorResolverInterface::class),
            new Reference(DnsKitSettingsProviderInterface::class),
            new Reference('twig'),
            new Reference('form.factory'),
            new Reference('router'),
            new Reference(DnsKitPages::class),
            $clock,
            new Reference('translator', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            $allowUnauthenticated,
        ]))->setPublic(true)->addTag('controller.service_arguments'));
    }

    /**
     * The console commands.
     */
    private static function commands(ContainerBuilder $container, bool $snapshot): void
    {
        $container->setDefinition(CommandSupport::class, new Definition(CommandSupport::class, [new Reference(DnsTenantResolverInterface::class)]));
        foreach ($snapshot ? self::COMMANDS + self::SNAPSHOT_COMMANDS : self::COMMANDS as $class => $name) {
            $arguments = match ($class) {
                ZonesListCommand::class                                                               => [new Reference(DnsZoneServiceInterface::class), new Reference(CommandSupport::class)],
                SecretsRotateCommand::class                                                           => [new Reference(SecretRotation::class)],
                SchemaCheckCommand::class                                                             => [new Reference(self::P . 'connection'), new Reference(TableNames::class), $snapshot],
                RefreshCommand::class                                                                 => [new Reference(DnsSnapshotRefresher::class), new Reference(CommandSupport::class)],
                SnapshotPurgeCommand::class, ConnectionPurgeCommand::class, TenantEraseCommand::class => [new Reference(DnsSnapshotMaintenance::class)],
                ConnectionRemoveCommand::class                                                        => [new Reference(DnsConnectionServiceInterface::class), new Reference(CommandSupport::class), $snapshot ? new Reference(DnsSnapshotMaintenance::class) : null],
                default                                                                               => [new Reference(DnsConnectionServiceInterface::class), new Reference(CommandSupport::class)],
            };
            $container->setDefinition($class, (new Definition($class, $arguments))->addTag('console.command', ['command' => $name]));
        }
    }
}

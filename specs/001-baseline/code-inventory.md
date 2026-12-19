# Code inventory — 100% traceability

**Baseline spec**: [`spec.md`](spec.md)
**Package**: `nowo-tech/dns-kit-bundle`
**Last audited**: 2026-12-19 (0.3.2 Unreleased, branch `fix/zmy-hardening-0.3.2`)

Scope: every file under `src/` (PHP classes, interfaces, enums and traits, the Doctrine XML mappings, the Twig templates and the routes file, the
translation catalogues; `src/Testing` ships with the package and counts as production). Audit command:
`find src -type f | wc -l` → **240**. Requirement IDs are defined in [`spec.md`](spec.md#functional-requirements).

| Source file | Spec section | Requirement IDs |
| --- | --- | --- |
| `src/Application/ConnectionAccess.php` | Access and tenancy | FR-ACCESS-002, FR-SECRET-001 |
| `src/Application/DnsConnectionService.php` | Connections and secrets | FR-CONN-001 |
| `src/Application/DnsConnectionServiceInterface.php` | Connections and secrets | FR-CONN-001 |
| `src/Application/DnsKitGuard.php` | Access and tenancy | FR-ACCESS-001 |
| `src/Application/DnsRecordService.php` | Zones, records and writes | FR-REC-001 |
| `src/Application/DnsRecordServiceInterface.php` | Zones, records and writes | FR-REC-001 |
| `src/Application/DnsSnapshotMaintenance.php` | Snapshot and refresh | FR-SNAP-005 |
| `src/Application/DnsSnapshotReader.php` | Snapshot and refresh | FR-SNAP-004 |
| `src/Application/DnsSnapshotReaderInterface.php` | Snapshot and refresh | FR-SNAP-004 |
| `src/Application/DnsSnapshotRefresher.php` | Snapshot and refresh | FR-SNAP-002 |
| `src/Application/DnsSnapshotRefresherInterface.php` | Snapshot and refresh | FR-SNAP-002 |
| `src/Application/DnsWriteExecutor.php` | Zones, records and writes | FR-WRITE-001, FR-WRITE-002 |
| `src/Application/DnsZoneService.php` | Zones, records and writes | FR-ZONE-001 |
| `src/Application/DnsZoneServiceInterface.php` | Zones, records and writes | FR-ZONE-001 |
| `src/Application/ProviderRegistry.php` | Provider port | FR-PORT-001 |
| `src/Application/RecordRules.php` | Zones, records and writes | FR-REC-001 |
| `src/Application/RefreshLeaseLost.php` | Snapshot and refresh | FR-SNAP-002 |
| `src/Application/RefreshPacer.php` | Snapshot and refresh | FR-SNAP-002 |
| `src/Application/RefreshRun.php` | Snapshot and refresh | FR-SNAP-002 |
| `src/Application/SecretRotation.php` | Connections and secrets | FR-SECRET-002 |
| `src/Application/WriteTicket.php` | Zones, records and writes | FR-WRITE-001 |
| `src/Bridge/AuditKit/AuditKitDnsAuditSink.php` | Events, audit, storage, console, translations | FR-AUDIT-001 |
| `src/Bridge/DoctrineEncrypt/DoctrineEncryptDnsSecretBox.php` | Connections and secrets | FR-SECRET-001, FR-SECRET-002 |
| `src/Bridge/InstanceSettings/DnsKitSettingsSection.php` | Bundle and DI | FR-BUNDLE-002 |
| `src/Bridge/InstanceSettings/InstanceSettingsDnsKitSettingsProvider.php` | Bundle and DI | FR-BUNDLE-002 |
| `src/Bridge/Messenger/MessengerDnsConnectionPurgeQueue.php` | Snapshot and refresh | FR-SNAP-005 |
| `src/Bridge/Messenger/MessengerDnsRefreshQueue.php` | Snapshot and refresh | FR-SNAP-003 |
| `src/Bridge/Messenger/PurgeDnsConnection.php` | Snapshot and refresh | FR-SNAP-005 |
| `src/Bridge/Messenger/PurgeDnsConnectionHandler.php` | Snapshot and refresh | FR-SNAP-005 |
| `src/Bridge/Messenger/RefreshDnsConnection.php` | Snapshot and refresh | FR-SNAP-003 |
| `src/Bridge/Messenger/RefreshDnsConnectionHandler.php` | Snapshot and refresh | FR-SNAP-003 |
| `src/Bridge/Scheduler/DnsKitScheduleProvider.php` | Snapshot and refresh | FR-SNAP-003 |
| `src/Bridge/Scheduler/RefreshAllDnsConnections.php` | Snapshot and refresh | FR-SNAP-003 |
| `src/Bridge/Scheduler/RefreshAllDnsConnectionsHandler.php` | Snapshot and refresh | FR-SNAP-003 |
| `src/Domain/Dto/ConnectionView.php` | Connections and secrets | FR-CONN-001 |
| `src/Domain/Dto/CreatedZone.php` | Zones, records and writes | FR-ZONE-001 |
| `src/Domain/Dto/DnsAuditEntry.php` | Events, audit, storage, console, translations | FR-AUDIT-001 |
| `src/Domain/Dto/DnsCommandContext.php` | Access and tenancy | FR-ACCESS-001, FR-WRITE-001 |
| `src/Domain/Dto/DnsRecord.php` | Zones, records and writes | FR-REC-001 |
| `src/Domain/Dto/DnsRecordValues.php` | Events, audit, storage, console, translations | FR-EVENT-001 |
| `src/Domain/Dto/Page.php` | Zones, records and writes | FR-ZONE-001, FR-REC-001 |
| `src/Domain/Dto/PageRequest.php` | Snapshot and refresh | FR-SNAP-004 |
| `src/Domain/Dto/ProviderAccount.php` | Cloudflare adapter | FR-CF-003 |
| `src/Domain/Dto/ProviderCapabilities.php` | Provider port | FR-PORT-001 |
| `src/Domain/Dto/RecordFilter.php` | Snapshot and refresh | FR-SNAP-004 |
| `src/Domain/Dto/RecordInput.php` | Zones, records and writes | FR-REC-001 |
| `src/Domain/Dto/RecordPatch.php` | Zones, records and writes | FR-REC-001 |
| `src/Domain/Dto/RecordSnapshotView.php` | Snapshot and refresh | FR-SNAP-004 |
| `src/Domain/Dto/RecordWriteResult.php` | Zones, records and writes | FR-REC-001 |
| `src/Domain/Dto/RefreshReport.php` | Snapshot and refresh | FR-SNAP-002 |
| `src/Domain/Dto/RefreshStateView.php` | Snapshot and refresh | FR-SNAP-002 |
| `src/Domain/Dto/SnapshotPage.php` | Snapshot and refresh | FR-SNAP-004 |
| `src/Domain/Dto/SnapshotWarning.php` | Snapshot and refresh | FR-SNAP-002 |
| `src/Domain/Dto/TokenCheck.php` | Cloudflare adapter | FR-CF-002 |
| `src/Domain/Dto/Zone.php` | Zones, records and writes | FR-ZONE-001 |
| `src/Domain/Dto/ZoneDeletion.php` | Zones, records and writes | FR-ZONE-001 |
| `src/Domain/Dto/ZoneDetails.php` | Cloudflare adapter | FR-CF-003 |
| `src/Domain/Dto/ZoneFilter.php` | Snapshot and refresh | FR-SNAP-004 |
| `src/Domain/Dto/ZoneSnapshotView.php` | Snapshot and refresh | FR-SNAP-004 |
| `src/Domain/Dto/ZoneWriteResult.php` | Zones, records and writes | FR-ZONE-001, FR-WRITE-001 |
| `src/Domain/Enum/ConnectionStatus.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Enum/DnsAction.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Enum/DnsPermission.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Enum/DnsScope.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Enum/EnrichmentGap.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Enum/RecordType.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Enum/RefreshOutcome.php` | Snapshot and refresh | FR-SNAP-002 |
| `src/Domain/Enum/RefreshPhase.php` | Snapshot and refresh | FR-SNAP-002 |
| `src/Domain/Enum/RefreshReason.php` | Snapshot and refresh | FR-SNAP-002 |
| `src/Domain/Enum/RefreshStatus.php` | Snapshot and refresh | FR-SNAP-002 |
| `src/Domain/Enum/ScopeState.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Enum/SslMode.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Enum/TokenStatus.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Enum/WriteOutcome.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Enum/ZoneStatus.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Enum/ZoneType.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Event/DnsConnectionAdded.php` | Events, audit, storage, console, translations | FR-EVENT-001 |
| `src/Domain/Event/DnsConnectionChecked.php` | Events, audit, storage, console, translations | FR-EVENT-001 |
| `src/Domain/Event/DnsConnectionRelabelled.php` | Events, audit, storage, console, translations | FR-EVENT-001 |
| `src/Domain/Event/DnsConnectionRemoved.php` | Events, audit, storage, console, translations | FR-EVENT-001 |
| `src/Domain/Event/DnsConnectionTokenReplaced.php` | Events, audit, storage, console, translations | FR-EVENT-001 |
| `src/Domain/Event/DnsEvent.php` | Events, audit, storage, console, translations | FR-EVENT-001 |
| `src/Domain/Event/DnsEventFields.php` | Events, audit, storage, console, translations | FR-EVENT-001 |
| `src/Domain/Event/DnsRecordCreated.php` | Events, audit, storage, console, translations | FR-EVENT-001 |
| `src/Domain/Event/DnsRecordDeleted.php` | Events, audit, storage, console, translations | FR-EVENT-001 |
| `src/Domain/Event/DnsRecordUpdated.php` | Events, audit, storage, console, translations | FR-EVENT-001 |
| `src/Domain/Event/DnsSnapshotRefreshFailed.php` | Snapshot and refresh | FR-SNAP-002 |
| `src/Domain/Event/DnsSnapshotRefreshed.php` | Snapshot and refresh | FR-SNAP-002 |
| `src/Domain/Event/DnsZoneCreated.php` | Events, audit, storage, console, translations | FR-EVENT-001 |
| `src/Domain/Event/DnsZoneDeleted.php` | Events, audit, storage, console, translations | FR-EVENT-001 |
| `src/Domain/Exception/DnsAccessDeniedException.php` | Provider port | FR-PORT-001 |
| `src/Domain/Exception/DnsAlreadyExistsException.php` | Provider port | FR-PORT-001 |
| `src/Domain/Exception/DnsAuthenticationException.php` | Provider port | FR-PORT-001 |
| `src/Domain/Exception/DnsKitException.php` | Provider port | FR-PORT-001 |
| `src/Domain/Exception/DnsLimitExceededException.php` | Provider port | FR-PORT-001 |
| `src/Domain/Exception/DnsNotFoundException.php` | Provider port | FR-PORT-001 |
| `src/Domain/Exception/DnsProviderResponseException.php` | Provider port | FR-PORT-001 |
| `src/Domain/Exception/DnsProviderUnavailableException.php` | Provider port | FR-PORT-001 |
| `src/Domain/Exception/DnsRateLimitedException.php` | Provider port | FR-PORT-001 |
| `src/Domain/Exception/DnsScopeMissingException.php` | Provider port | FR-PORT-001 |
| `src/Domain/Exception/DnsSecretKeyUnavailableException.php` | Provider port | FR-PORT-001 |
| `src/Domain/Exception/DnsSecretUnsealException.php` | Provider port | FR-PORT-001 |
| `src/Domain/Exception/DnsValidationException.php` | Provider port | FR-PORT-001 |
| `src/Domain/Exception/DnsWriteInProgressException.php` | Provider port | FR-PORT-001 |
| `src/Domain/Exception/ExceptionClass.php` | Snapshot and refresh (`exception_class` without an anonymous class's file path, 0.3.2) | FR-SNAP-002 |
| `src/Domain/Exception/StaleDnsRecordException.php` | Provider port | FR-PORT-001 |
| `src/Domain/Exception/ZoneDeletionNotConfirmedException.php` | Provider port | FR-PORT-001 |
| `src/Domain/Model/ConnectionRecord.php` | Connections and secrets | FR-CONN-001 |
| `src/Domain/Model/WriteLogEntry.php` | Zones, records and writes | FR-WRITE-001 |
| `src/Domain/Port/DnsAccessCheckerInterface.php` | Access and tenancy | FR-ACCESS-001 |
| `src/Domain/Port/DnsActorResolverInterface.php` | Access and tenancy | FR-ACCESS-001 |
| `src/Domain/Port/DnsAuditSinkInterface.php` | Events, audit, storage, console, translations | FR-AUDIT-001 |
| `src/Domain/Port/DnsConnectionPurgeQueueInterface.php` | Snapshot and refresh | FR-SNAP-005 |
| `src/Domain/Port/DnsConnectionStoreInterface.php` | Connections and secrets | FR-CONN-001, FR-STORAGE-001 |
| `src/Domain/Port/DnsDataEraserInterface.php` | Snapshot and refresh | FR-SNAP-005 |
| `src/Domain/Port/DnsEventPublisherInterface.php` | Events, audit, storage, console, translations | FR-EVENT-001 |
| `src/Domain/Port/DnsIdGeneratorInterface.php` | Events, audit, storage, console, translations | FR-STORAGE-001 |
| `src/Domain/Port/DnsKitSettingsProviderInterface.php` | Bundle and DI | FR-BUNDLE-002 |
| `src/Domain/Port/DnsProviderInterface.php` | Provider port | FR-PORT-001 |
| `src/Domain/Port/DnsRefreshQueueInterface.php` | Snapshot and refresh | FR-SNAP-003 |
| `src/Domain/Port/DnsSecretBoxInterface.php` | Connections and secrets | FR-SECRET-001 |
| `src/Domain/Port/DnsSleeperInterface.php` | Snapshot and refresh | FR-SNAP-002 |
| `src/Domain/Port/DnsSnapshotStoreInterface.php` | Snapshot and refresh | FR-SNAP-001 |
| `src/Domain/Port/DnsTenantGateInterface.php` | Access and tenancy | FR-ACCESS-001 |
| `src/Domain/Port/DnsTenantResolverInterface.php` | Access and tenancy | FR-ACCESS-001 |
| `src/Domain/Port/DnsWriteLogInterface.php` | Zones, records and writes | FR-WRITE-001 |
| `src/Domain/Port/DnsWriteRunnerInterface.php` | Zones, records and writes | FR-WRITE-002 |
| `src/Domain/Settings/DnsKitSettings.php` | Bundle and DI | FR-BUNDLE-002 |
| `src/Domain/Settings/SettingDefinition.php` | Bundle and DI | FR-BUNDLE-002 |
| `src/Domain/Value/ActorRef.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Value/ConnectionId.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Value/ConnectionLabel.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Value/ContentFingerprint.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Value/DnsApiToken.php` | Identifiers and values | FR-ID-001, FR-SECRET-001 |
| `src/Domain/Value/DnsSubjectRef.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Value/ExactId.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Value/IdempotencyKey.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Value/Priority.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Value/ProviderAccountId.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Value/ProviderKey.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Value/ProviderRecordId.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Value/ProviderZoneId.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Value/RecordContent.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Value/RecordName.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Value/SealedSecret.php` | Connections and secrets | FR-SECRET-001 |
| `src/Domain/Value/SecretContext.php` | Connections and secrets | FR-SECRET-001 |
| `src/Domain/Value/TenantRef.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Value/Ttl.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Value/ZoneName.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Value/ZoneSnapshotId.php` | Snapshot and refresh | FR-SNAP-004 |
| `src/Infrastructure/Cloudflare/Backoff.php` | Cloudflare adapter | FR-CF-001 |
| `src/Infrastructure/Cloudflare/CloudflareAnswer.php` | Cloudflare adapter | FR-CF-001 |
| `src/Infrastructure/Cloudflare/CloudflareClient.php` | Cloudflare adapter | FR-CF-001 |
| `src/Infrastructure/Cloudflare/CloudflareDnsProvider.php` | Cloudflare adapter | FR-CF-002, FR-CF-003 |
| `src/Infrastructure/Cloudflare/CloudflareErrorMapper.php` | Cloudflare adapter | FR-CF-004 |
| `src/Infrastructure/Cloudflare/CloudflareMapper.php` | Cloudflare adapter | FR-CF-003 |
| `src/Infrastructure/Dbal/ConnectionOnlyRegistry.php` | Events, audit, storage, console, translations | FR-STORAGE-001, FR-WRITE-002 |
| `src/Infrastructure/Dbal/DbalConnectionStore.php` | Events, audit, storage, console, translations | FR-STORAGE-001, FR-WRITE-002 |
| `src/Infrastructure/Dbal/DbalDataEraser.php` | Snapshot and refresh | FR-SNAP-005 |
| `src/Infrastructure/Dbal/DbalSnapshotStore.php` | Snapshot and refresh | FR-SNAP-001 |
| `src/Infrastructure/Dbal/DbalValues.php` | Events, audit, storage, console, translations | FR-STORAGE-001, FR-WRITE-002 |
| `src/Infrastructure/Dbal/DbalWriteLog.php` | Events, audit, storage, console, translations | FR-STORAGE-001, FR-WRITE-002 |
| `src/Infrastructure/Dbal/DbalWriteRunner.php` | Events, audit, storage, console, translations | FR-STORAGE-001, FR-WRITE-002 |
| `src/Infrastructure/Dbal/TableNames.php` | Events, audit, storage, console, translations | FR-STORAGE-001, FR-WRITE-002 |
| `src/Infrastructure/Doctrine/Entity/DnsConnection.php` | Events, audit, storage, console, translations | FR-STORAGE-001 |
| `src/Infrastructure/Doctrine/Entity/DnsWriteLogEntry.php` | Events, audit, storage, console, translations | FR-STORAGE-001 |
| `src/Infrastructure/Doctrine/SchemaMetadataListener.php` | Events, audit, storage, console, translations | FR-STORAGE-001 |
| `src/Infrastructure/Doctrine/SnapshotEntity/DnsRecordSnapshot.php` | Snapshot and refresh | FR-SNAP-001 |
| `src/Infrastructure/Doctrine/SnapshotEntity/DnsRefreshState.php` | Snapshot and refresh | FR-SNAP-001 |
| `src/Infrastructure/Doctrine/SnapshotEntity/DnsZoneSnapshot.php` | Snapshot and refresh | FR-SNAP-001 |
| `src/Infrastructure/Secret/Base64Url.php` | Connections and secrets | FR-SECRET-001 |
| `src/Infrastructure/Secret/SodiumDnsSecretBox.php` | Connections and secrets | FR-SECRET-001 |
| `src/Infrastructure/Support/AlwaysEnabledDnsTenantGate.php` | Access and tenancy | FR-ACCESS-001 |
| `src/Infrastructure/Support/ClockDnsSleeper.php` | Snapshot and refresh | FR-SNAP-002 |
| `src/Infrastructure/Support/ConfiguredDnsKitSettingsProvider.php` | Bundle and DI | FR-BUNDLE-002 |
| `src/Infrastructure/Support/DeferredDnsConnectionPurgeQueue.php` | Snapshot and refresh | FR-SNAP-005 |
| `src/Infrastructure/Support/DeferredDnsRefreshQueue.php` | Snapshot and refresh | FR-SNAP-003 |
| `src/Infrastructure/Support/PsrLogDnsAuditSink.php` | Events, audit, storage, console, translations | FR-AUDIT-001 |
| `src/Infrastructure/Support/SingleTenantResolver.php` | Access and tenancy | FR-ACCESS-001 |
| `src/Infrastructure/Support/SymfonyDnsEventPublisher.php` | Events, audit, storage, console, translations | FR-EVENT-001 |
| `src/Infrastructure/Support/UuidV7IdGenerator.php` | Events, audit, storage, console, translations | FR-STORAGE-001 |
| `src/Infrastructure/Symfony/Command/CommandSupport.php` | Events, audit, storage, console, translations | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Command/ConnectionAddCommand.php` | Events, audit, storage, console, translations | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Command/ConnectionCheckCommand.php` | Events, audit, storage, console, translations | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Command/ConnectionListCommand.php` | Events, audit, storage, console, translations | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Command/ConnectionPurgeCommand.php` | Snapshot and refresh | FR-SNAP-005 |
| `src/Infrastructure/Symfony/Command/ConnectionRemoveCommand.php` | Events, audit, storage, console, translations | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Command/RefreshCommand.php` | Snapshot and refresh | FR-SNAP-002 |
| `src/Infrastructure/Symfony/Command/SchemaCheckCommand.php` | Events, audit, storage, console, translations | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Command/SecretsRotateCommand.php` | Events, audit, storage, console, translations | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Command/SnapshotPurgeCommand.php` | Snapshot and refresh | FR-SNAP-005 |
| `src/Infrastructure/Symfony/Command/TenantEraseCommand.php` | Snapshot and refresh | FR-SNAP-005 |
| `src/Infrastructure/Symfony/Command/ZonesListCommand.php` | Events, audit, storage, console, translations | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Controller/DnsKitController.php` | Pages and access events | FR-UI-001 |
| `src/Infrastructure/Symfony/DependencyInjection/Compiler/DnsKitPass.php` | Bundle and DI | FR-BUNDLE-001 |
| `src/Infrastructure/Symfony/DependencyInjection/Compiler/HttpClientCheckPass.php` | Cloudflare adapter (build-time warnings for a host HTTP client, 0.3.2) | FR-CF-001 |
| `src/Infrastructure/Symfony/DependencyInjection/Compiler/TwigPathsPass.php` | Bundle and DI (Twig namespace `@NowoDnsKitBundle`, overrides first) | FR-BUNDLE-001 |
| `src/Infrastructure/Symfony/DependencyInjection/ConfigurationTree.php` | Bundle and DI | FR-BUNDLE-001 |
| `src/Infrastructure/Symfony/DependencyInjection/Requirement.php` | Bundle and DI | FR-BUNDLE-001 |
| `src/Infrastructure/Symfony/DependencyInjection/ServiceDefinitions.php` | Bundle and DI | FR-BUNDLE-001 |
| `src/Infrastructure/Symfony/Event/ConnectionAccessCheckEvent.php` | Pages and access events | FR-UI-002 |
| `src/Infrastructure/Symfony/Event/DnsAccessCheckEvent.php` | Pages and access events | FR-UI-002 |
| `src/Infrastructure/Symfony/Event/DnsKitEvents.php` | Events, audit, storage, console, translations | FR-EVENT-001 |
| `src/Infrastructure/Symfony/Event/RecordAccessCheckEvent.php` | Pages and access events | FR-UI-002 |
| `src/Infrastructure/Symfony/Event/ZoneAccessCheckEvent.php` | Pages and access events | FR-UI-002 |
| `src/Infrastructure/Symfony/Form/ConnectionType.php` | Pages and access events | FR-UI-001 |
| `src/Infrastructure/Symfony/Form/RecordFilterType.php` | Pages and access events | FR-UI-001 |
| `src/Infrastructure/Symfony/Form/ZoneFilterType.php` | Pages and access events | FR-UI-001 |
| `src/Infrastructure/Symfony/Routing/DnsKitRouteLoader.php` | Pages and access events | FR-UI-001 |
| `src/Infrastructure/Symfony/Security/AllowAllDnsAccessChecker.php` | Access and tenancy | FR-ACCESS-001 |
| `src/Infrastructure/Symfony/Security/ConfigurableDnsAccessChecker.php` | Access and tenancy | FR-ACCESS-001 |
| `src/Infrastructure/Symfony/Security/EventDnsAccessChecker.php` | Pages and access events | FR-UI-002 |
| `src/Infrastructure/Symfony/Security/SecurityActorResolver.php` | Access and tenancy | FR-ACCESS-001 |
| `src/Infrastructure/Symfony/Ui/DnsKitPages.php` | Pages and access events | FR-UI-001 |
| `src/NowoDnsKitBundle.php` | Bundle and DI | FR-BUNDLE-001, FR-STORAGE-001 |
| `src/Resources/config/doctrine-snapshot/DnsRecordSnapshot.orm.xml` | Snapshot and refresh | FR-SNAP-001 |
| `src/Resources/config/doctrine-snapshot/DnsRefreshState.orm.xml` | Snapshot and refresh | FR-SNAP-001 |
| `src/Resources/config/doctrine-snapshot/DnsZoneSnapshot.orm.xml` | Snapshot and refresh | FR-SNAP-001 |
| `src/Resources/config/doctrine/DnsConnection.orm.xml` | Events, audit, storage, console, translations | FR-STORAGE-001 |
| `src/Resources/config/doctrine/DnsWriteLogEntry.orm.xml` | Events, audit, storage, console, translations | FR-STORAGE-001 |
| `src/Resources/config/routes.php` | Pages and access events | FR-UI-001 |
| `src/Resources/translations/NowoDnsKitBundle.ca.yaml` | Events, audit, storage, console, translations | FR-I18N-001 |
| `src/Resources/translations/NowoDnsKitBundle.de.yaml` | Events, audit, storage, console, translations | FR-I18N-001 |
| `src/Resources/translations/NowoDnsKitBundle.en.yaml` | Events, audit, storage, console, translations | FR-I18N-001 |
| `src/Resources/translations/NowoDnsKitBundle.es.yaml` | Events, audit, storage, console, translations | FR-I18N-001 |
| `src/Resources/translations/NowoDnsKitBundle.eu.yaml` | Events, audit, storage, console, translations | FR-I18N-001 |
| `src/Resources/translations/NowoDnsKitBundle.fr.yaml` | Events, audit, storage, console, translations | FR-I18N-001 |
| `src/Resources/translations/NowoDnsKitBundle.gl.yaml` | Events, audit, storage, console, translations | FR-I18N-001 |
| `src/Resources/translations/NowoDnsKitBundle.it.yaml` | Events, audit, storage, console, translations | FR-I18N-001 |
| `src/Resources/translations/NowoDnsKitBundle.nl.yaml` | Events, audit, storage, console, translations | FR-I18N-001 |
| `src/Resources/translations/NowoDnsKitBundle.pt.yaml` | Events, audit, storage, console, translations | FR-I18N-001 |
| `src/Resources/views/_notice.html.twig` | Pages and access events | FR-UI-001 |
| `src/Resources/views/_truncated.html.twig` | Pages and access events | FR-UI-001 |
| `src/Resources/views/connection_form.html.twig` | Pages and access events | FR-UI-001 |
| `src/Resources/views/connections.html.twig` | Pages and access events | FR-UI-001 |
| `src/Resources/views/zone.html.twig` | Pages and access events | FR-UI-001 |
| `src/Resources/views/zones.html.twig` | Pages and access events | FR-UI-001 |
| `src/Testing/DnsProviderContractTestCase.php` | Provider port | FR-PORT-002 |
| `src/Testing/FakeCloudflareApi.php` | Provider port | FR-PORT-002 |
| `src/Testing/StaticDnsLookup.php` | Provider port | FR-PORT-002 |

## Coverage summary

| Spec section | Files |
| --- | --- |
| Access and tenancy | 12 |
| Connections and secrets | 12 |
| Zones, records and writes | 19 |
| Snapshot and refresh | 54 |
| Provider port | 22 |
| Events, audit, storage, console, translations | 51 |
| Bundle and DI | 12 |
| Cloudflare adapter | 10 |
| Identifiers and values | 30 |
| Pages and access events | 18 |
| **Total production sources** | **240** |

Mapped files: **240 / 240** (100%). Excluded from the inventory: `tests/`, `demo/`, `docs/` and the repository tooling.

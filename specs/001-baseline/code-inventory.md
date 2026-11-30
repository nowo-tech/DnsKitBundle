# Code inventory — 100% traceability

**Baseline spec**: [`spec.md`](spec.md)
**Package**: `nowo-tech/dns-kit-bundle`
**Last audited**: 2026-12-02 (0.1.0, branch `feat/0.1.0`)

Scope: every file under `src/` (PHP classes, interfaces, enums and traits, the two Doctrine XML mappings, the
translation catalogues; `src/Testing` ships with the package and counts as production). Audit command:
`find src -type f | wc -l` → **166**. Requirement IDs are defined in [`spec.md`](spec.md#functional-requirements).

| Source file | Spec section | Requirement IDs |
| --- | --- | --- |
| `src/Application/ConnectionAccess.php` | Access and tenancy | FR-ACCESS-002, FR-SECRET-001 |
| `src/Application/DnsConnectionService.php` | Connections and secrets | FR-CONN-001 |
| `src/Application/DnsConnectionServiceInterface.php` | Connections and secrets | FR-CONN-001 |
| `src/Application/DnsKitGuard.php` | Access and tenancy | FR-ACCESS-001 |
| `src/Application/DnsRecordService.php` | Zones, records and writes | FR-REC-001 |
| `src/Application/DnsRecordServiceInterface.php` | Zones, records and writes | FR-REC-001 |
| `src/Application/DnsWriteExecutor.php` | Zones, records and writes | FR-WRITE-001, FR-WRITE-002 |
| `src/Application/DnsZoneService.php` | Zones, records and writes | FR-ZONE-001 |
| `src/Application/DnsZoneServiceInterface.php` | Zones, records and writes | FR-ZONE-001 |
| `src/Application/ProviderRegistry.php` | Provider port | FR-PORT-001 |
| `src/Application/RecordRules.php` | Zones, records and writes | FR-REC-001 |
| `src/Application/SecretRotation.php` | Connections and secrets | FR-SECRET-002 |
| `src/Application/WriteTicket.php` | Zones, records and writes | FR-WRITE-001 |
| `src/Bridge/AuditKit/AuditKitDnsAuditSink.php` | Events, audit, storage, console, translations | FR-AUDIT-001 |
| `src/Bridge/DoctrineEncrypt/DoctrineEncryptDnsSecretBox.php` | Connections and secrets | FR-SECRET-001, FR-SECRET-002 |
| `src/Bridge/InstanceSettings/DnsKitSettingsSection.php` | Bundle and DI | FR-BUNDLE-002 |
| `src/Bridge/InstanceSettings/InstanceSettingsDnsKitSettingsProvider.php` | Bundle and DI | FR-BUNDLE-002 |
| `src/Domain/Dto/ConnectionView.php` | Connections and secrets | FR-CONN-001 |
| `src/Domain/Dto/CreatedZone.php` | Zones, records and writes | FR-ZONE-001 |
| `src/Domain/Dto/DnsAuditEntry.php` | Events, audit, storage, console, translations | FR-AUDIT-001 |
| `src/Domain/Dto/DnsCommandContext.php` | Access and tenancy | FR-ACCESS-001, FR-WRITE-001 |
| `src/Domain/Dto/DnsRecord.php` | Zones, records and writes | FR-REC-001 |
| `src/Domain/Dto/DnsRecordValues.php` | Events, audit, storage, console, translations | FR-EVENT-001 |
| `src/Domain/Dto/Page.php` | Zones, records and writes | FR-ZONE-001, FR-REC-001 |
| `src/Domain/Dto/ProviderAccount.php` | Cloudflare adapter | FR-CF-003 |
| `src/Domain/Dto/ProviderCapabilities.php` | Provider port | FR-PORT-001 |
| `src/Domain/Dto/RecordInput.php` | Zones, records and writes | FR-REC-001 |
| `src/Domain/Dto/RecordPatch.php` | Zones, records and writes | FR-REC-001 |
| `src/Domain/Dto/RecordWriteResult.php` | Zones, records and writes | FR-REC-001 |
| `src/Domain/Dto/TokenCheck.php` | Cloudflare adapter | FR-CF-002 |
| `src/Domain/Dto/Zone.php` | Zones, records and writes | FR-ZONE-001 |
| `src/Domain/Dto/ZoneDeletion.php` | Zones, records and writes | FR-ZONE-001 |
| `src/Domain/Dto/ZoneDetails.php` | Cloudflare adapter | FR-CF-003 |
| `src/Domain/Dto/ZoneWriteResult.php` | Zones, records and writes | FR-ZONE-001, FR-WRITE-001 |
| `src/Domain/Enum/ConnectionStatus.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Enum/DnsAction.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Enum/DnsPermission.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Enum/DnsScope.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Enum/EnrichmentGap.php` | Identifiers and values | FR-ID-001 |
| `src/Domain/Enum/RecordType.php` | Identifiers and values | FR-ID-001 |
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
| `src/Domain/Exception/StaleDnsRecordException.php` | Provider port | FR-PORT-001 |
| `src/Domain/Exception/ZoneDeletionNotConfirmedException.php` | Provider port | FR-PORT-001 |
| `src/Domain/Model/ConnectionRecord.php` | Connections and secrets | FR-CONN-001 |
| `src/Domain/Model/WriteLogEntry.php` | Zones, records and writes | FR-WRITE-001 |
| `src/Domain/Port/DnsAccessCheckerInterface.php` | Access and tenancy | FR-ACCESS-001 |
| `src/Domain/Port/DnsActorResolverInterface.php` | Access and tenancy | FR-ACCESS-001 |
| `src/Domain/Port/DnsAuditSinkInterface.php` | Events, audit, storage, console, translations | FR-AUDIT-001 |
| `src/Domain/Port/DnsConnectionStoreInterface.php` | Connections and secrets | FR-CONN-001, FR-STORAGE-001 |
| `src/Domain/Port/DnsEventPublisherInterface.php` | Events, audit, storage, console, translations | FR-EVENT-001 |
| `src/Domain/Port/DnsIdGeneratorInterface.php` | Events, audit, storage, console, translations | FR-STORAGE-001 |
| `src/Domain/Port/DnsKitSettingsProviderInterface.php` | Bundle and DI | FR-BUNDLE-002 |
| `src/Domain/Port/DnsProviderInterface.php` | Provider port | FR-PORT-001 |
| `src/Domain/Port/DnsSecretBoxInterface.php` | Connections and secrets | FR-SECRET-001 |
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
| `src/Infrastructure/Cloudflare/Backoff.php` | Cloudflare adapter | FR-CF-001 |
| `src/Infrastructure/Cloudflare/CloudflareAnswer.php` | Cloudflare adapter | FR-CF-001 |
| `src/Infrastructure/Cloudflare/CloudflareClient.php` | Cloudflare adapter | FR-CF-001 |
| `src/Infrastructure/Cloudflare/CloudflareDnsProvider.php` | Cloudflare adapter | FR-CF-002, FR-CF-003 |
| `src/Infrastructure/Cloudflare/CloudflareErrorMapper.php` | Cloudflare adapter | FR-CF-004 |
| `src/Infrastructure/Cloudflare/CloudflareMapper.php` | Cloudflare adapter | FR-CF-003 |
| `src/Infrastructure/Dbal/ConnectionOnlyRegistry.php` | Events, audit, storage, console, translations | FR-STORAGE-001, FR-WRITE-002 |
| `src/Infrastructure/Dbal/DbalConnectionStore.php` | Events, audit, storage, console, translations | FR-STORAGE-001, FR-WRITE-002 |
| `src/Infrastructure/Dbal/DbalValues.php` | Events, audit, storage, console, translations | FR-STORAGE-001, FR-WRITE-002 |
| `src/Infrastructure/Dbal/DbalWriteLog.php` | Events, audit, storage, console, translations | FR-STORAGE-001, FR-WRITE-002 |
| `src/Infrastructure/Dbal/DbalWriteRunner.php` | Events, audit, storage, console, translations | FR-STORAGE-001, FR-WRITE-002 |
| `src/Infrastructure/Dbal/TableNames.php` | Events, audit, storage, console, translations | FR-STORAGE-001, FR-WRITE-002 |
| `src/Infrastructure/Doctrine/Entity/DnsConnection.php` | Events, audit, storage, console, translations | FR-STORAGE-001 |
| `src/Infrastructure/Doctrine/Entity/DnsWriteLogEntry.php` | Events, audit, storage, console, translations | FR-STORAGE-001 |
| `src/Infrastructure/Doctrine/SchemaMetadataListener.php` | Events, audit, storage, console, translations | FR-STORAGE-001 |
| `src/Infrastructure/Secret/Base64Url.php` | Connections and secrets | FR-SECRET-001 |
| `src/Infrastructure/Secret/SodiumDnsSecretBox.php` | Connections and secrets | FR-SECRET-001 |
| `src/Infrastructure/Support/AlwaysEnabledDnsTenantGate.php` | Access and tenancy | FR-ACCESS-001 |
| `src/Infrastructure/Support/ConfiguredDnsKitSettingsProvider.php` | Bundle and DI | FR-BUNDLE-002 |
| `src/Infrastructure/Support/PsrLogDnsAuditSink.php` | Events, audit, storage, console, translations | FR-AUDIT-001 |
| `src/Infrastructure/Support/SingleTenantResolver.php` | Access and tenancy | FR-ACCESS-001 |
| `src/Infrastructure/Support/SymfonyDnsEventPublisher.php` | Events, audit, storage, console, translations | FR-EVENT-001 |
| `src/Infrastructure/Support/UuidV7IdGenerator.php` | Events, audit, storage, console, translations | FR-STORAGE-001 |
| `src/Infrastructure/Symfony/Command/CommandSupport.php` | Events, audit, storage, console, translations | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Command/ConnectionAddCommand.php` | Events, audit, storage, console, translations | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Command/ConnectionCheckCommand.php` | Events, audit, storage, console, translations | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Command/ConnectionListCommand.php` | Events, audit, storage, console, translations | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Command/ConnectionRemoveCommand.php` | Events, audit, storage, console, translations | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Command/SchemaCheckCommand.php` | Events, audit, storage, console, translations | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Command/SecretsRotateCommand.php` | Events, audit, storage, console, translations | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/Command/ZonesListCommand.php` | Events, audit, storage, console, translations | FR-CONSOLE-001 |
| `src/Infrastructure/Symfony/DependencyInjection/Compiler/DnsKitPass.php` | Bundle and DI | FR-BUNDLE-001 |
| `src/Infrastructure/Symfony/DependencyInjection/ConfigurationTree.php` | Bundle and DI | FR-BUNDLE-001 |
| `src/Infrastructure/Symfony/DependencyInjection/Requirement.php` | Bundle and DI | FR-BUNDLE-001 |
| `src/Infrastructure/Symfony/DependencyInjection/ServiceDefinitions.php` | Bundle and DI | FR-BUNDLE-001 |
| `src/Infrastructure/Symfony/Event/DnsKitEvents.php` | Events, audit, storage, console, translations | FR-EVENT-001 |
| `src/Infrastructure/Symfony/Security/AllowAllDnsAccessChecker.php` | Access and tenancy | FR-ACCESS-001 |
| `src/Infrastructure/Symfony/Security/ConfigurableDnsAccessChecker.php` | Access and tenancy | FR-ACCESS-001 |
| `src/Infrastructure/Symfony/Security/SecurityActorResolver.php` | Access and tenancy | FR-ACCESS-001 |
| `src/NowoDnsKitBundle.php` | Bundle and DI | FR-BUNDLE-001, FR-STORAGE-001 |
| `src/Resources/config/doctrine/DnsConnection.orm.xml` | Events, audit, storage, console, translations | FR-STORAGE-001 |
| `src/Resources/config/doctrine/DnsWriteLogEntry.orm.xml` | Events, audit, storage, console, translations | FR-STORAGE-001 |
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
| `src/Testing/DnsProviderContractTestCase.php` | Provider port | FR-PORT-002 |
| `src/Testing/FakeCloudflareApi.php` | Provider port | FR-PORT-002 |
| `src/Testing/StaticDnsLookup.php` | Provider port | FR-PORT-002 |

## Coverage summary

| Spec section | Files |
| --- | --- |
| Access and tenancy | 12 |
| Connections and secrets | 12 |
| Zones, records and writes | 19 |
| Provider port | 22 |
| Events, audit, storage, console, translations | 51 |
| Bundle and DI | 11 |
| Cloudflare adapter | 9 |
| Identifiers and values | 30 |
| **Total production sources** | **166** |

Mapped files: **166 / 166** (100%). Excluded from the inventory: `tests/`, `demo/`, `docs/` and the repository tooling.

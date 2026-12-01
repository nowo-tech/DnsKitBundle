# Upgrading

## Table of contents

- [To 0.2.0](#to-020)
- [To 0.1.0](#to-010)

## To 0.2.0

Nothing changes unless you opt in; no configuration key was renamed and no table changes.

1. `composer update nowo-tech/dns-kit-bundle`. The kit now requires `twig/extra-bundle` and `twig/string-extra`
   (REQ-TWIG-004; Flex registers `TwigExtraBundle`).
2. To use the snapshot: set `nowo_dns_kit.snapshot.enabled: true`, create the three new tables
   (`doctrine:migrations:diff` or the reference DDL in [INSTALLATION.md](INSTALLATION.md#reference-ddl)), check with
   `nowo:dns-kit:schema-check`, then route `Nowo\DnsKitBundle\Bridge\Messenger\RefreshDnsConnection` to an async
   transport (or cron `nowo:dns-kit:refresh --all --requested` without Messenger) and schedule
   `nowo:dns-kit:snapshot:purge` ([CONFIGURATION.md](CONFIGURATION.md#snapshot-and-refresh-020)).
3. With the snapshot on, `expectedVersion` on `DnsZoneServiceInterface::delete()` and
   `DnsRecordServiceInterface::update()` / `delete()` is checked against the snapshot row (`DNS_010` when stale)
   instead of being refused with `expected_version_unsupported`; `DnsZoneDeleted::$recordCountAtDeletion` is filled.
   With the snapshot off, nothing changes.
4. With the snapshot on, removing a connection marks it `removing` and deletes its snapshot in chunks; a conflict
   after that answers `CONFLICT_002` and `nowo:dns-kit:connection:purge` finishes the removal.
5. Pages: `ui.enabled: true` and import `@NowoDnsKitBundle/Resources/config/routes.php`
   ([CONFIGURATION.md](CONFIGURATION.md#pages-020)).
6. Access-check events: the guard now dispatches `nowo_dns_kit.connection_access_check`, `zone_access_check` and
   `record_access_check` for every person check (the default answer is your checker's; nothing changes without
   listeners).
7. If you implement `DnsSnapshotRefresherInterface` or `DnsSnapshotReaderInterface` yourself, note they are new in
   0.2.0; no existing interface gained a method.

Deprecations: none.

## To 0.1.0

First release. Nothing to migrate:

1. `composer require nowo-tech/dns-kit-bundle`.
2. Generate the sodium root key into `NOWO_DNS_KIT_KEYS` / `NOWO_DNS_KIT_CURRENT_KEY_ID` (or set
   `secrets.box: doctrine_encrypt`).
3. Create the tables `nowo_dns_connection` and `nowo_dns_write_log` ([INSTALLATION.md](INSTALLATION.md)).
4. Map the roles (`security.*_roles`) or alias your own access checker, tenant gate and resolvers.

Deprecations: none (no direct deprecation in CI, REQ-SF-005).

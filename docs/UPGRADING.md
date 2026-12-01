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
4. With the snapshot on, removing a connection marks it `removing` (it disappears from every list at once) and the
   purge of its snapshot runs off the request: route `PurgeDnsConnection` to an async transport, or cron
   `nowo:dns-kit:connection:purge` without Messenger.
5. Pages: `ui.enabled: true` and import `@NowoDnsKitBundle/Resources/config/routes.php`
   ([CONFIGURATION.md](CONFIGURATION.md#pages-020)).
6. Access-check events: the guard now dispatches the chain `nowo_dns_kit.connection_access_check`, then
   `zone_access_check`, then `record_access_check` (as far as the subject goes) for every person check; a deny at any
   level wins. Lists (`DnsConnectionServiceInterface::list()`, the reader) are filtered per object. Without listeners
   and with a tenant-level checker nothing changes.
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

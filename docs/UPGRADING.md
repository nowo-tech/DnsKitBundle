# Upgrading

## Table of contents

- [To 0.2.1](#to-021)
- [To 0.2.0](#to-020)
- [To 0.1.0](#to-010)

## To 0.2.1

No configuration key, table or interface method changes.

1. `composer update nowo-tech/dns-kit-bundle`.
2. **Hidden zones answer 404**: `DnsSnapshotReaderInterface::zone()` / `records()` throw `DnsNotFoundException`
   (`DNS_002`) instead of `DnsAccessDeniedException` when the person may not view the zone or its connection, and the
   zone page answers 404 instead of 403 (a denied connection's edit page already did). The tenant gate and a refused
   `View` keep answering 403. Adjust any code or test that expected 403 there.
3. **Cron for removed connections**: with the snapshot on and no Messenger purge (`refresh.queue: none`, or `auto`
   with no message bus) schedule `bin/console nowo:dns-kit:connection:purge` (every few minutes) or enable the
   Scheduler bridge; until it runs, a removed connection's snapshot stays (hidden) in the database. Its sealed token
   is now blanked at removal.
4. Narrowed snapshot lists (search, status, expiry, record type) now report in `total` only the rows the person may
   view; unfiltered lists are unchanged. The live lists leave out zones and records the person may not view.

Deprecations: none.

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

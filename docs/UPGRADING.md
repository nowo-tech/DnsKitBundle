# Upgrading

## Table of contents

- [To 0.3.3](#to-033)
- [To 0.3.2](#to-032)
- [To 0.3.0](#to-030)
- [To 0.2.1](#to-021)
- [To 0.2.0](#to-020)
- [To 0.1.0](#to-010)

## To 0.3.3

No configuration key, table or interface method changes. `composer update nowo-tech/dns-kit-bundle`. The
DoctrineEncrypt secret box error message no longer carries the file path of an anonymous encryptor class.

## To 0.3.2

No configuration key, table or interface method changes.

1. `composer update nowo-tech/dns-kit-bundle`.
2. **If you set `providers.cloudflare.http_client`**, read CONFIGURATION "HTTP client": do not point it at the
   framework client `http_client`, at a client the profiler traces, or at a client with `retry_failed`. The build now
   writes a warning to the container's compiler log for those (it never fails). To log the calls, remove the key and
   decorate `nowo_dns_kit.http_client` with a decorator that redacts the `Authorization` header and stores no body.
3. A zone whose only change is the number of skipped records no longer gets a new version. Code that reacted to
   such a version bump reads `ZoneSnapshotView::$warnings` instead.
4. `exception_class` in log lines and in the stored failure detail no longer carries the file path of an anonymous
   exception class (it stops at `@anonymous`).

## To 0.3.0

No configuration key, table or interface method changes.

1. `composer update nowo-tech/dns-kit-bundle`.
2. **Twig namespace `@NowoDnsKitBundle`** (REQ-TWIG-002): the pages now render `@NowoDnsKitBundle/<subpath>`. The
   override directory does not change: files under `templates/bundles/NowoDnsKitBundle/` keep winning. Paths you
   registered for the old namespace (`twig.paths: {'%kernel.project_dir%/x': NowoDnsKit}`, a custom
   `twig.default_path`) are searched for the new one too, so existing overrides keep applying.
3. **`@NowoDnsKit` is deprecated**: it still resolves (Symfony registers it for the bundle), but replace every
   `@NowoDnsKit/` and `@!NowoDnsKit/` in your own templates and code with `@NowoDnsKitBundle/` and `@!NowoDnsKitBundle/`.
   It is removed in 1.0.0.
4. **Messenger handlers** carry `#[AsMessageHandler]` (REQ-MSG-001). The kit still registers them itself (they are
   not autoconfigured), so nothing changes in your wiring; do not register them a second time.

## To 0.2.1

No configuration key, table or interface method changes.

1. `composer update nowo-tech/dns-kit-bundle`.
2. **Hidden objects answer 404**: when the person holds the permission but it is refused on a connection, zone or
   record they may not even view (`View` on that object refused too, by a listener or a per-object checker), every
   service throws `DnsNotFoundException` (`DNS_002`) instead of `DnsAccessDeniedException`: the reader's `zone()` /
   `records()`, `listLive()`, the zone and record writes, the connection services and refresh requests; the zone page
   answers 404 instead of 403 (a denied connection's edit page already did). `DnsSnapshotReaderInterface::zones()`
   with a connection filter on a hidden connection returns an empty page (as for an unknown connection) instead of
   403. A refusal on an object the person can view (for example a listener that blocks only writes), the tenant gate
   and a refused permission as such keep answering 403. Adjust any code or test that expected 403 for a hidden object.
3. **Cron for removed connections**: with the snapshot on and no Messenger purge (`refresh.queue: none`, or `auto`
   with no message bus) schedule `bin/console nowo:dns-kit:connection:purge` (every few minutes) or enable the
   Scheduler bridge; until it runs, a removed connection's snapshot stays (hidden) in the database. Its sealed token
   is now blanked at removal.
4. **Run `bin/console nowo:dns-kit:connection:purge` once after updating**: connections already marked `removing` by
   0.2.0 still hold their real sealed token until they are purged (only new removals blank it).
5. **Narrowed snapshot lists** (search, status, expiry, record type) for a person now count only the rows the person
   may view and are read only as far as the requested page needs: `SnapshotPage::$exactTotal` false means `total` is a
   lower bound (use `hasMore()` for "next"; the pages then show previous / next without "of N"), and
   `SnapshotPage::$truncated` true means the list was cut at `DnsSnapshotReader::SEARCH_SCAN` (2000) matches.
   Unfiltered lists and system contexts are unchanged. The new `SnapshotPage` constructor arguments are optional. The
   live lists leave out zones and records the person may not view.
6. **Reserved key id**: `removed` can no longer be a secret-box key id (`secrets.keys`, DoctrineEncrypt `key_id` /
   `previous`); it marks the blanked token of a removed connection. Rename such a key (add it under a new id, run
   `nowo:dns-kit:secrets:rotate`) before updating.
7. **UiKit**: the pages need `nowo-tech/ui-kit-bundle` ^2.77 (pagination without a total); the package declares a
   conflict with older versions, so `composer update nowo-tech/dns-kit-bundle nowo-tech/ui-kit-bundle` together.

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

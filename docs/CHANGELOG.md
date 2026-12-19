# Changelog

All notable changes to this project are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project adheres to
[Semantic Versioning](https://semver.org/).

## Table of contents

- [[Unreleased]](#unreleased)
- [[0.3.3] - 2026-12-19](#033---2026-12-19)
- [[0.3.2] - 2026-12-19](#032---2026-12-19)
- [[0.3.1] - 2026-12-18](#031---2026-12-18)
- [[0.3.0] - 2026-12-17](#030---2026-12-17)
- [[0.2.1] - 2026-12-01](#021---2026-12-01)
- [[0.2.0] - 2026-12-01](#020---2026-12-01)
- [[0.1.0] - 2026-11-30](#010---2026-11-30)

## [Unreleased]

## [0.3.3] - 2026-12-19

### Fixed

- **No file path in the secret box configuration error (ZMZ-I3).** The `LogicException` of the DoctrineEncrypt
  secret box names the encryptor class cut at the NUL byte (new `ExceptionClass::ofObject()`), so an anonymous
  encryptor no longer puts a file path in the message.

### Documentation

- CONFIGURATION "Build-time warnings" states the limits of the check: explicit wiring only, so an autowired host
  wrapper is not seen (ZMZ-I1), and a debug-only log, so a prod-only `retry_failed` is not reported (ZMZ-I2).

## [0.3.2] - 2026-12-19

### Security

- **Host HTTP client traps are named and warned about at build (ZMY-L1, ZMY-L2, ZMY-I1).** CONFIGURATION "HTTP
  client" now says what a client set with `providers.cloudflare.http_client` can still do: the framework client
  `http_client` and every client the profiler traces (`TraceableHttpClient`) store the request headers, the API
  token included, and logging decorators of the framework client log the kit's calls; `retry_failed`
  (`RetryableHttpClient`) repeats `POST` requests, so a zone or a record can be created twice; a proxy (option or
  environment variables) decides the peer instead of the pinned address and a TLS-inspecting proxy sees the token.
  It shows a redacting decorator of `nowo_dns_kit.http_client`, the recommended way to log the calls. A new compiler
  pass (`HttpClientCheckPass`) follows `nowo_dns_kit.http_client` through aliases, decorators and wrapped clients and
  writes a warning to the container's compiler log for the framework client, a traced client or a retrying client.
  It never fails the build and changes no service; the kit's own client gives no warning.

### Fixed

- **No file path in `exception_class` (ZMY-I2).** The class of an anonymous exception (`Parent@anonymous`, a NUL
  byte, then the defining file and line) is cut at the NUL byte before it reaches a log line or the stored failure
  detail (`last_error_detail`). Every `exception_class` the kit logs uses the new `ExceptionClass::of()`.
- **Skipped-count changes no longer mark a zone changed (ZMY-I3).** The zone comparison ignores the warnings kept in
  `gaps`, so a run whose only difference is the number of skipped records leaves the zone `same` (no version bump,
  not counted in `changed`). The warnings are still written.

### Documentation

- Skipped zones and records are not in the local mirror until they read cleanly (ZMY-I4): CLOUDFLARE "What a refresh
  reads and skips" and USAGE say so.
- CONTRACT F3 names the registrar route the kit reads since 0.3.1
  (`GET accounts/{acc}/registrar/registrations/{domain}`).

## [0.3.1] - 2026-12-18

### Fixed

- **A snapshot refresh no longer fails (`DNS_009`, phase `records`) on a real Cloudflare account because of one
  record.** A listed record of a kept type whose values the kit refuses (for example a null MX `.`, a CAA tag other
  than issue / issuewild / iodef, a TXT longer than the kit keeps) used to turn into a permanent "unexpected answer"
  for the whole run. Listings are now tolerant: such a record is skipped with a `record_malformed` warning (type and
  static reason only), a record of a type the kit does not manage (NS, PTR, HTTPS, SVCB, TLSA, URI, LOC, CERT, DS,
  DNSKEY, NAPTR, SSHFP, SMIMEA, OPENPGPKEY, ...) is skipped and counted (`record_type_unsupported`), a zone object the
  kit cannot read is skipped (`zone_malformed`), and unknown fields are ignored. Single-object answers (writes,
  `findZone`, `findRecord`) stay strict.
- **Warnings on the snapshot** (additive): `SnapshotWarning` (`code`, `count`, `recordType`, `section`, `reason`) on
  `ZoneSnapshotView::$warnings` (kept inside the zone's `gaps` JSON, no schema change), `RefreshReport::$warnings`,
  `DnsSnapshotRefreshed::$warnings`, `Page::$warnings` and `ZoneDetails::$warnings`, plus one log line per run with
  codes and counts only.
- **TXT content** sent by Cloudflare as several quoted character strings (split at 255 bytes, for example DKIM keys)
  is joined back instead of being kept with its quotes.
- **Optional sections degrade instead of failing**: the SSL mode and the registrar expiry answer a `scope_missing`
  gap and a `section_unavailable` warning (reason `permission`) on a 403 and also on a refusal with an authentication
  code (9109, 10000), which used to fail the run and could mark the connection invalid. The registrar expiry now
  reads `GET accounts/{account}/registrar/registrations/{domain}` (the `registrar/domains` route is no longer in the
  Cloudflare API schema), and so does the registrar probe of the token check.
- **Tokens whose account list is empty or unreadable** (a user token with only zone-level permissions): the token
  check no longer reports `account_read` as present for an empty list, no longer fails on an odd `GET accounts`
  answer, and uses the accounts of the zones it sees for the account-token verification and the registrar probe.
  Refreshes never depended on accounts (zones are listed without an account filter); this is now covered by tests.
- **Diagnosable failures**: the `DNS kit refresh failed.` log line carries the exception class, a static reason, the
  HTTP status, the provider codes and the kit's own (static) message; the stored failure detail gains
  `exception_class` and `reason` (additive). `DnsProviderResponseException` has a static `reason`
  (`envelope_invalid`, `body_too_large`, `provider_refused`, `result_invalid`, `unexpected_failure`). Never the
  token, a body or record content.
- **The Cloudflare calls can be instrumented**: they go through the documented service `nowo_dns_kit.http_client`
  (decoratable), or through a client of the host with the optional bootstrap key `providers.cloudflare.http_client`
  (see CONFIGURATION "HTTP client"). Without it nothing changes.
- The Cloudflare adapter's "to verify" notes now state what was verified against the Cloudflare API v4 schema and
  docs, with the sources.

## [0.3.0] - 2026-12-17

### Added

- Twig namespace `@NowoDnsKitBundle` (REQ-TWIG-002), registered by `TwigPathsPass` when `ui.enabled` is true:
  `templates/bundles/NowoDnsKitBundle/` first, then the paths registered for the old namespace, then the bundle views
  (plus `@!NowoDnsKitBundle`). USAGE documents the override procedure, the freeze rule and the `<subpath>` list
  (REQ-TWIG-001).
- `#[AsMessageHandler]` on the refresh, purge and scheduled refresh handlers (REQ-MSG-001); the kit keeps
  registering them explicitly.
- `TwigPathsPass` registers a `FileExistenceResource` for `templates/bundles/NowoDnsKitBundle/`, so creating that
  override directory invalidates the dev cache.

### Changed

- Dependency updates (2026-12) and the code/test fixes the new tool versions require; no runtime change.
- The pages and their includes render `@NowoDnsKitBundle/...`.
- Tables of contents list every `##` / `###` section (REQ-DOCS-005).

### Deprecated

- The Twig namespace `@NowoDnsKit` (Symfony's default name, used up to 0.2.x); removed in 1.0.0. See UPGRADING
  "To 0.3.0".

## [0.2.1] - 2026-12-01

Target 0.2.1 (delta audit ZGB of 0.2.0).

### Fixed

- A purge hand-off that fails after a committed removal (transport down, a handler run inline that fails) is logged
  instead of answering 500; `connection:purge` or the Scheduler bridge finishes the connection (ZGB-L1).
- A refresh racing a connection removal no longer leaves orphan state, zone or record rows: the request, lease and
  apply units lock the connection row first and require it active; a run whose connection is removed mid-way stops
  (skipped, reason `connection`) (ZGB-L2).
- The live lists (`DnsZoneServiceInterface::listLive()`, `DnsRecordServiceInterface::listLive()`) leave out zones and
  records the person may not view, like the snapshot reader (ZGB-L4).
- A narrowed snapshot list (search, status, expiry, record type) counts only the rows the person may view in
  `total`, so a total is no longer an oracle on the content of hidden records (ZGB-L5). It is read only as far as the
  requested page needs (2000 matches at most): `SnapshotPage` gains `exactTotal`, `truncated` and `hasMore()`, the
  total is exact only when the read ended without filling the page plus one row, else a lower bound made only of the
  request and the returned page (offset + rows shown + 1 when another permitted row was found; never a count of the
  rows read, so neither the total nor its exactness depends on hidden rows), paging works up to the cap with previous / next
  links (no "of N") when the total is not exact, and the pages say "More than 2000 matches… refine the search" past
  it (ZGE-M1, ZGE-L1, ZGH-L1, ZGH-L2). The pages need `nowo-tech/ui-kit-bundle` ^2.77 (conflict with older).
- The scheduled tick sends its refresh requests before it finishes pending removals; a failed request or a purge
  conflict there is logged and never stops the other step (ZGB-L6, ZGE-L3).
- A run whose connection is found invalid mid-way is recorded as failed (`DNS_004`, lease freed) instead of being
  skipped silently (ZGE-I1).
- The pending-removal loop pages over the raw rows: a malformed row no longer ends it early (ZGB-I1).
- `nowo:dns-kit:connection:remove` exits 0 with "removed; purge pending" when only the purge after the committed
  removal meets a lock conflict (ZGB-I3).

### Changed

- Removing a connection with the snapshot on blanks its sealed token in the same unit as the `removing` mark; the
  rotation command skips connections being removed (ZGB-L3).
- A deny on a connection, zone or record the person may not even view (the permission is held, `View` on the object
  is refused) is "not found" (`DNS_002`, page 404) instead of "forbidden" (403) in every service and page; a refusal
  on an object the person can view stays 403; a zone list filtered on a hidden connection is empty, like one
  filtered on an unknown connection (ZGB-I2, ZGE-L2, ZGH-L3).
- The key id `removed` is reserved and refused by both secret boxes (ZGE-I3).
- Docs: a cron for `nowo:dns-kit:connection:purge` is required whenever the purge is not sent through Messenger
  (`refresh.queue: none`, or `auto` with no message bus) (ZGB-L3); a write's follow-up refresh request is skipped for
  every connection that is not active (removing **or invalid**), which the 0.2.0 entry below described as removing
  only (ZGB-I5); access-check subjects carry provider zone and record ids (ZGB-I4); run `connection:purge` once after
  updating, as connections already `removing` keep their real sealed token until purged (ZGE-I2).

## [0.2.0] - 2026-12-01

Target 0.2.0 (contract sections 9 and 16, Q-DNS-9, Q-DNS-10, Q-DNS-12; immediate audit of the permissions UI before
the tag).

### Added

- Snapshot (opt-in, `snapshot.enabled`): tables `dns_zone_snapshot`, `dns_record_snapshot`, `dns_refresh_state`
  (read-only XML / attribute mapping, mapped only when enabled), `DnsSnapshotStoreInterface` on DBAL.
- `DnsSnapshotRefresherInterface`: `request()` (debounced, queued, answers at once), `refreshNow()`,
  `refreshTenant()`; leased, paced (`outbound.max_requests_per_second`), fetch-first runs applied in short chunks,
  sweeps only after complete fetches, zone tombstones, failures recorded with code, time and detail; events
  `DnsSnapshotRefreshed` and `DnsSnapshotRefreshFailed` (audited as `dns.snapshot.refresh_failed`).
- `DnsSnapshotReaderInterface`: zones (search, connection, status, expiring, deleted), a zone, its records (type,
  search), connection refresh states; tenant-scoped and paged.
- Messenger bridge (`RefreshDnsConnection` + handler, `refresh.queue`), Scheduler bridge (schedule `nowo_dns_kit`,
  `refresh.scheduler`), deferred queue without Messenger.
- Commands `nowo:dns-kit:refresh`, `nowo:dns-kit:snapshot:purge`, `nowo:dns-kit:connection:purge`,
  `nowo:dns-kit:tenant:erase`; `schema-check` checks the snapshot tables when enabled.
- `expectedVersion` on zone delete and record update / delete checked against the snapshot (`DNS_010`, no provider
  call); writes stamp the snapshot in their unit and request a follow-up refresh; `recordCountAtDeletion` filled.
- Optional read-only UiKit pages (`ui.enabled`, `@NowoDnsKitBundle/Resources/config/routes.php`): connections with
  *Test connection*, rename, token replacement, check, refresh (202), removal; zone list and zone records; refresh
  state. Access-check events `CONNECTION_ACCESS_CHECK`, `ZONE_ACCESS_CHECK`, `RECORD_ACCESS_CHECK` for every person
  check (a deny wins).
- Runtime settings `outbound.max_requests_per_second`, `limits.max_zones_per_connection`,
  `limits.max_records_per_zone`, `snapshot.tombstone_days`, `snapshot.stale_after_hours`, `refresh.debounce_seconds`,
  `refresh.lease_seconds` (Instance Settings fields included); bootstrap keys `snapshot.enabled`, `refresh.queue`,
  `refresh.scheduler`, `ui.*`.
- Translations of the pages in the 10 locales.
- Lists filtered per object (audit ZFY-F1): connections, zones and records a person may not view are left out; the
  access-check events form a chain (connection, zone, record) for every check and a deny at any level wins (ZFY-F2).
- `PurgeDnsConnection` (Messenger) and `DnsConnectionPurgeQueueInterface`: a removal from a web request only marks the
  connection `removing`; the purge runs off the request (ZFY-F4).
- Build checks: the pages need form CSRF protection (ZFY-F5); `refresh.scheduler.enabled` refuses
  `refresh.queue: none` (ZFY-F7).

### Changed

- With the snapshot on, removing a connection marks it `removing` and defers the chunked purge (keyset-paged deletes;
  refresh state first). Connections being removed are not listed; writes and follow-up requests landing on them write
  nothing (ZFY-F9).
- A refresh request made during a run is sent again whether the run succeeded, failed or lost its lease (ZFY-F7).
- Pages answer a refused query value (for example a search with invalid UTF-8) with a 400 page, never a 500
  (ZFY-F10); `refreshTenant()` skips a refused or removed connection instead of stopping (ZFY-F10).
- Requires `twig/extra-bundle` and `twig/string-extra` (REQ-TWIG-004: the kit ships Twig templates).
- Demo: Symfony 8.2; the demo uses the bundle's pages and the snapshot.

## [0.1.0] - 2026-11-30

Target 0.1.0 (contract v0.1, slice S1, Q-DNS-1..14 as recommended; immediate security audit before the tag).

### Added

- Provider port `DnsProviderInterface` with `ProviderCapabilities`, and the conformance suite
  `Nowo\DnsKitBundle\Testing\DnsProviderContractTestCase` for later providers.
- Cloudflare adapter: constant base URL `https://api.cloudflare.com/client/v4/`, OutboundUrlGuard (private addresses
  never allowed, public IP pinned), no redirects, idle timeout and total duration cap, response size cap, 429 / 5xx
  backoff in the console only, env-only kill switch `outbound.enabled`.
- Token check with scope probes (Q-DNS-7: unproven scopes are `Unknown`) and the optional SSL-mode and
  registrar-expiry enrichments (Q-DNS-8: a missing scope is a gap).
- Account list, zone and record CRUD (A, AAAA, CNAME, TXT, MX, CAA, SRV), typed-name zone delete (Q-DNS-3),
  idempotent writes: idempotency key reserved before the call, "already exists / already gone" mappings (Q-DNS-11).
- Tenant connections (label + token) sealed through `DnsSecretBoxInterface`: sodium default with env-only keys, a
  DoctrineEncrypt bridge, rotation (`nowo:dns-kit:secrets:rotate`); global API keys refused; only the last four
  characters readable; no env fallback.
- Post-commit events (ids, action, values with TXT `sha256:`-hashed, Q-DNS-6) and audit entries (PSR-3 sink, AuditKit
  bridge).
- Host ports: access checker (deny by default, role-based default), tenant gate, tenant and actor resolvers, audit sink,
  settings provider (REQ-RUNTIME-004) with the settings table and an Instance Settings bridge.
- DBAL storage (`nowo_dns_connection`, `nowo_dns_write_log`) inside transaction-doctrine write units; no provider call
  inside a transaction (refused); per-tenant slot cap; `CONFLICT_001` / `CONFLICT_002`.
- Console: `nowo:dns-kit:connection:{add,check,list,remove}`, `nowo:dns-kit:zones:list`,
  `nowo:dns-kit:secrets:rotate`, `nowo:dns-kit:schema-check`.
- Demo (Symfony 8.1, FrankenPHP worker, fake Cloudflare API), Flex recipe, 10 locales.
- Immediate security audit ZFN folded in: the idempotency takeover window follows the settings and a taken-over
  write answers `CONFLICT_002` without events (L1); status, scope and check updates bump the version (L2);
  `zone_delete.require_no_records` fails closed and counts records of every type (L3); relabel and remove refuse an
  open transaction (L4); `outbound.backoff` (`auto` / `always` / `never`); the default checker reads the token's role
  names; literal `secrets.keys` refused in `prod`; canary extended to the console and the DoctrineEncrypt box.

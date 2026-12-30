# Feature Specification: DnsKitBundle baseline

**Feature branch**: `feat/0.1.0`
**Created**: 2026-12-02
**Status**: Baseline of 0.1.0, extended with 0.2.0 ([`002-snapshot-refresh-ui`](../002-snapshot-refresh-ui/spec.md)) (contract v0.1, [docs/CONTRACT.md](../../docs/CONTRACT.md); answers
[docs/QUESTIONS.md](../../docs/QUESTIONS.md))
**Input**: host application spec `270-cloudflare-domains`, tasks T001 (block A) and T007 (block B); owner answers
Q-DNS-1..14 (2026-12-02).  
**Code inventory**: [`code-inventory.md`](code-inventory.md)  
**Integrator specification**: [`docs/SPEC-DRIVEN-DEVELOPMENT.md`](../../docs/SPEC-DRIVEN-DEVELOPMENT.md) (integrator docs: [installation](../../docs/INSTALLATION.md), [configuration](../../docs/CONFIGURATION.md), [usage](../../docs/USAGE.md))

## Summary

A tenant-scoped DNS management kit: per-tenant connections (label + sealed API token) to a DNS provider, a
provider-neutral port with a Cloudflare adapter, zone and record services with idempotent writes, host ports for
access, tenancy, actors, secrets, audit and settings, and post-commit events with TXT values hashed. 0.2.0 adds the
optional snapshot (leased, chunked, fetch-first refresh; reader; tombstones; purges; tenant erasure) and the optional
read-only UiKit pages with their access-check events.

## User scenarios

### US-01 — Connect a provider account (Priority: P1)

A tenant admin pastes a Cloudflare API token and a label; the kit checks it (scopes as present / missing / unknown),
stores it sealed, and from then on shows only `****last4`. **Acceptance**: an expired or global key is refused; a
duplicate label is refused; the token appears in no log, event, exception, dump or column but the sealed one.

### US-02 — Manage zones and records (Priority: P1)

A permitted person lists zones, creates a zone (gets the name servers), creates / updates / deletes records of every
managed type, and deletes a zone by typing its name. **Acceptance**: a wrong typed name sends nothing; a retried
submit with the same key changes the provider once.

### US-03 — Tenant isolation (Priority: P1)

Two tenants with look-alike ids connect the same Cloudflare account. **Acceptance**: every call with the other
tenant's ids answers "not found"; a sealed token copied across tenants does not open.

### US-04 — Safe outbound calls (Priority: P1)

**Acceptance**: only `api.cloudflare.com` is called; private, loopback and metadata answers, redirects and malformed
ids are refused before any request; a web request never waits on a rate limit.

### US-05 — Host integration, standard and DDD (Priority: P2)

A standard host uses the defaults; a DDD host aliases its checker, gate, resolvers, box and settings provider and maps
the events to its bus. **Acceptance**: both host kinds run a write end to end in the test suite.

### US-06 — Worker mode and contention (Priority: P2)

**Acceptance**: 500 alternating-tenant calls on one kernel share nothing; races answer `CONFLICT_001` / `CONFLICT_002`
or a domain code, never a duplicate or a lost update.

### US-07 — Later providers (Priority: P3)

**Acceptance**: a provider adapter passes `DnsProviderContractTestCase`.

### US-08 — See zones without calling the provider (Priority: P1, 0.2.0)

A permitted person lists the tenant's zones (search, connection, status, expiring, deleted) and a zone's records
from the stored snapshot. **Acceptance**: a page load makes no provider call; another tenant's zone id is "not found".

### US-09 — Keep the snapshot fresh (Priority: P1, 0.2.0)

*Refresh* answers 202 at once; the console, Messenger or the Scheduler bridge run the refresh. **Acceptance**: a
failed run keeps the snapshot with the error code and time; two runs never overlap; a write during a run is not
reverted; a write requests its own follow-up refresh.

### US-10 — Manage connections from the pages (Priority: P2, 0.2.0)

A connection manager adds a connection after *Test connection*, renames it, replaces its token, checks it again and
removes it. **Acceptance**: every POST carries its CSRF token; the token is never shown; a stale form is refused.

## Functional requirements

### Bundle and DI

- **FR-BUNDLE-001**: Strict configuration tree; services registered from it; ports overridable by alias or key.
- **FR-BUNDLE-002**: Runtime settings through `DnsKitSettingsProviderInterface` (REQ-RUNTIME-004), declared, clamped,
  env-only controls never from a database.

### Provider port

- **FR-PORT-001**: `DnsProviderInterface` with capabilities; only `DnsKitException` subclasses thrown.
- **FR-PORT-002**: A shipped conformance suite and test doubles (fake Cloudflare API, static DNS answer).

### Cloudflare adapter

- **FR-CF-001**: Constant base URL, OutboundUrlGuard, no redirects, timeouts, size cap, console-only backoff, kill
  switch.
- **FR-CF-002**: Token verify with scope probes; unproven scopes are `Unknown`.
- **FR-CF-003**: Zones, records, accounts, enrichments mapped field by field; malformed answers refused.
- **FR-CF-004**: Refusals mapped by status and numeric codes only.

### Identifiers and values

- **FR-ID-001**: Value objects validated in the constructor (anchored rules), exact comparison, token redaction.

### Connections and secrets

- **FR-CONN-001**: Add, replace, relabel, remove, recheck, list connections per tenant, under version and cap.
- **FR-SECRET-001**: AEAD seal bound to tenant + connection; sodium default with env-only keys; DoctrineEncrypt bridge.
- **FR-SECRET-002**: Key rotation; an unknown key id never marks a connection invalid.

### Zones, records and writes

- **FR-ZONE-001**: Live zone list and details, zone create with account pick, zone delete with the typed name.
- **FR-REC-001**: Record create / update / delete with capability rules (proxied explicit, priority, TTL, SRV names).
- **FR-WRITE-001**: Provider call outside any transaction; write-log unit; idempotency key; "already" mappings.
- **FR-WRITE-002**: Conflicts `CONFLICT_001` / `CONFLICT_002`; per-connection lock for the bookkeeping.

### Access and tenancy

- **FR-ACCESS-001**: Guard first: tenant gate, then the access checker (deny by default); system contexts for the
  console.
- **FR-ACCESS-002**: Every lookup by `(tenant, id)` with an exact re-check; a foreign id is "not found".

### Events, audit, storage, console, translations

- **FR-EVENT-001**: Post-commit events with ids and values (TXT hashed); event names.
- **FR-AUDIT-001**: Audit entries to a sink (PSR-3 default, AuditKit bridge); strict or log failure mode.
- **FR-STORAGE-001**: Two DBAL tables, read-only mapping (XML / attributes), table prefix, binary key columns.
- **FR-CONSOLE-001**: Connection, zone, rotation and schema commands; token never an argument.
- **FR-I18N-001**: Error and settings messages in 10 locales, domain `NowoDnsKitBundle`.

### Snapshot and refresh (0.2.0)

- **FR-SNAP-001**: Three snapshot tables (zones, records, refresh state) mapped read-only only with `snapshot.enabled`;
  DBAL store with tenant re-checks, generation stamps, `local_written_at` and versions.
- **FR-SNAP-002**: Refresh run: lease, paced fetch first (no transaction), apply in units of one zone / 500 records
  under the lease, sweep only after a complete fetch, finish or fail with code / time / detail, events and audit.
- **FR-SNAP-003**: Requests debounced and queued (Messenger message, deferred queue without Messenger); Scheduler
  bridge fanning out one message per connection; `nowo:dns-kit:refresh`.
- **FR-SNAP-004**: Snapshot reader (zones, zone, records, connection states) behind `View`, tenant-scoped, paged;
  `expectedVersion` of zone and record writes checked against the snapshot rows before any provider call.
- **FR-SNAP-005**: Tombstones kept `snapshot.tombstone_days` and purged; connection removal marks `removing` and defers
  the keyset-paged chunked purge (Messenger `PurgeDnsConnection`, else `connection:purge` / Scheduler bridge);
  `tenant:erase`.

### Pages and access events (0.2.0)

- **FR-UI-001**: Optional UiKit pages (`ui.enabled`, routes file): connections with *Test connection*, relabel,
  token replacement, check, refresh (202), removal; zone list and zone records; deny by default, CSRF on every POST,
  404 for foreign ids, 403 page for a refused permission or a gated tenant.
- **FR-UI-002**: Access-check events dispatched as a chain (connection → zone → record) for every person check; a deny
  at any level wins; lists filtered per object (connections, zones, records).

## Key entities

- **Connection**: a tenant's label and sealed API token for one provider account.
- **Zone** and **DNS record**: what the provider port reads and writes.
- **Write log entry**: the bookkeeping of one write, with its own id. It is reserved under the idempotency key when the caller gives one; the key is optional.
- **Snapshot** (0.2.0): stored zones, records and refresh state per connection.

## Non-goals

The list of [CONTRACT.md section 1](../../docs/CONTRACT.md#1-purpose-and-non-goals) (0.x):

- Buying, transferring or renewing domains, and registrar contact data.
- Writing DNSSEC, page rules, firewall, Workers or SSL settings.
- A bulk zone-file import or export interface, and automatic SPF, DKIM or DMARC fixes.
- A view across tenants, providers other than Cloudflare, Cloudflare global API keys and OAuth.

## Assumptions

- The host application identifies the tenant and the actor, and grants access through the access checker (deny by default).
- Sealing keys come from the environment, never from a database.
- The provider token has the scopes that the wanted operations need.
- Background refresh and purges run through the console, Messenger or the Scheduler bridge.

## Validation

```bash
composer qa            # code style check and tests
composer phpstan       # static analysis
composer deptrac       # layer rules
composer test-coverage-100
make release-check     # full pre-release gate (Docker)
git ls-files src | wc -l   # must equal the inventory total (SC-005)
```

## Success criteria

- **SC-001**: 100 % line coverage of `src/`, PHPStan max, Deptrac and Igor clean.
- **SC-002**: The canary, isolation, SSRF and race tests pass on SQLite, MySQL 8.4, MariaDB 11.4 and PostgreSQL 17.
- **SC-003**: No real Cloudflare call and no real token anywhere in the repository or its tests.
- **SC-004** (0.2.0): A refresh of 100 zones / 5 000 records costs about 1 + 3 × 100 provider calls (plus record
  pages of 100) paced at `outbound.max_requests_per_second`; the snapshot pages answer from the database only.
- **SC-005**: **240/240** files under `src/` mapped in [`code-inventory.md`](code-inventory.md) (`git ls-files src`).

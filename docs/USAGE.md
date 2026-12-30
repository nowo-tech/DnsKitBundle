# Usage

## Table of contents

- [Concepts](#concepts)
- [Standard Symfony host](#standard-symfony-host)
  - [Connections](#connections)
  - [Zones](#zones)
  - [Records](#records)
- [DDD / hexagonal host](#ddd--hexagonal-host)
  - [Ports to implement](#ports-to-implement)
  - [Wiring](#wiring)
  - [Calling from a command handler](#calling-from-a-command-handler)
- [Contexts and idempotency](#contexts-and-idempotency)
- [Errors](#errors)
- [Events and audit](#events-and-audit)
- [Snapshot and refresh](#snapshot-and-refresh)
- [Pages](#pages)
  - [Overriding templates (REQ-TWIG-001)](#overriding-templates-req-twig-001)
  - [Access-check events](#access-check-events)
- [Console reference](#console-reference)
- [Provider contract test kit](#provider-contract-test-kit)
- [Testing your host](#testing-your-host)

## Concepts

- **Tenant** (`TenantRef`): the host's owner of connections (the host application: the billing account). Exact id, 1-128 visible
  ASCII characters; every lookup is `(tenant, id)` and a foreign id is "not found".
- **Connection**: a label (unique per tenant) and a sealed provider token. `ConnectionView` shows the label, provider,
  `tokenLast4`, token status and expiry, scopes (`present` / `missing` / `unknown`), accounts and version.
- **Context** (`DnsCommandContext`): tenant, actor, `system` flag and optional idempotency key of a call.
- **Provider** (`DnsProviderInterface`): Cloudflare; capabilities tell what a provider supports.
- Zones and records are **live** through the zone / record services (provider ids). With `snapshot.enabled` (0.2.0)
  the kit also keeps a **snapshot** of each connection's zones and records that pages read without calling the
  provider ([Snapshot and refresh](#snapshot-and-refresh)).

## Standard Symfony host

Inject the services (`DnsConnectionServiceInterface`, `DnsZoneServiceInterface`, `DnsRecordServiceInterface`) and the
resolvers. Never call them inside a database transaction or `#[AsWriteUnit]`: they call Cloudflare or publish events
that must follow the commit, and the kit refuses. The default access checker reads the user's roles and **ignores the
tenant**; a multi-tenant host aliases its own membership-aware checker ([DDD / hexagonal host](#ddd--hexagonal-host)).

```php
use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Port\DnsActorResolverInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsTenantResolverInterface;

$context = DnsCommandContext::forActor($tenants->current(), $actors->current());
```

### Connections

```php
$check = $connections->check($context, new DnsApiToken($plain));               // *Test connection*: nothing stored
foreach ($check->scopes as $scope => $state) { /* zone_read => present, dns_edit => unknown, … */ }

$view = $connections->add($context, new ConnectionLabel('Main'), new DnsApiToken($plain));
$view = $connections->replaceToken($context, $view->id, new DnsApiToken($newPlain), $view->version);
$view = $connections->relabel($context, $view->id, new ConnectionLabel('Production'), $view->version);
$view = $connections->recheck($context, $view->id);
$connections->remove($context, $view->id, $view->version);
$views = $connections->list($context);
```

Render the token field as a `PasswordType` with `always_empty: true` and `autocomplete="off"`; never echo it back.

### Zones

```php
$page    = $zones->listLive($context, $connectionId);            // Page<Zone>, ->nextCursor for the next page
$details = $zones->details($context, $connectionId, $zoneId);     // ->sslMode, ->registrarExpiresOn, ->gaps
$created = $zones->create($context, $connectionId, new ZoneName('example.com'));     // account picked when only one
$created->nameServers;                                            // point the registrar at them
$zones->delete($context, $connectionId, $zoneId, new ZoneDeletion(new ZoneName($typedByThePerson)));
```

`delete()` compares the typed name with the provider's current zone name before any call (`DNS_011` otherwise).

### Records

```php
$name = new ZoneName('example.com');
$records->create($context, $connectionId, $zoneId, new RecordInput(
    RecordName::inZone('www', $name),                     // '@', relative, or an FQDN in the zone
    RecordContent::of(RecordType::A, '192.0.2.10'),
    new Ttl(Ttl::AUTOMATIC),
    proxied: false,                                        // required for A / AAAA / CNAME on Cloudflare, no default
));
$records->create($context, $connectionId, $zoneId, new RecordInput(RecordName::inZone('@', $name), RecordContent::of(RecordType::MX, 'mail.example.com'), new Ttl(3600), priority: new Priority(10)));
$records->create($context, $connectionId, $zoneId, new RecordInput(RecordName::inZone('@', $name), RecordContent::caaOf(0, 'issue', 'letsencrypt.org'), new Ttl(1)));
$records->create($context, $connectionId, $zoneId, new RecordInput(RecordName::inZone('_sip._tcp', $name), RecordContent::srvOf(5, 5060, 'sip.example.com'), new Ttl(1), priority: new Priority(10)));
$records->update($context, $connectionId, $zoneId, $recordId, new RecordPatch(ttl: new Ttl(300), proxied: true));
$records->delete($context, $connectionId, $zoneId, $recordId);
```

Type and name of a record are immutable (delete and create instead). TTL is `1` (automatic) or at least the provider's
minimum (Cloudflare 60, to verify).

## DDD / hexagonal host

The public API is interfaces, `final readonly` value objects and DTOs, and enums of `Nowo\DnsKitBundle\Domain` and
`Nowo\DnsKitBundle\Application`, with no Symfony, Doctrine or HTTP types (Deptrac checks it,
[ARCHITECTURE.md](ARCHITECTURE.md)).

### Ports to implement

| Port | What you return |
| --- | --- |
| `Domain\Port\DnsAccessCheckerInterface` | `isGranted(DnsPermission, TenantRef, ?ActorRef, ?DnsSubjectRef)`: your permission sets (the host application: `domains.view|create|edit|delete|connections`) |
| `Domain\Port\DnsTenantGateInterface` | `isEnabled(TenantRef)`: your plan module; checked by every call, system runs included |
| `Domain\Port\DnsTenantResolverInterface` | the current tenant (console default, 0.2.0 UI) |
| `Domain\Port\DnsActorResolverInterface` | the current actor |
| `Domain\Port\DnsSecretBoxInterface` | optional: your vault (or `secrets.box: doctrine_encrypt`) |
| `Domain\Port\DnsAuditSinkInterface` | optional: your audit store (or the AuditKit bridge) |
| `Domain\Port\DnsKitSettingsProviderInterface` | optional: runtime settings from your store; the kit clamps them |

### Wiring

```yaml
nowo_dns_kit:
    doctrine: { entity_manager: dns, mapping: xml }     # a connection of your own, XML mapping
    gate: App\Infrastructure\Dns\PlanDnsGate
    tenant_resolver: App\Infrastructure\Dns\BillingAccountResolver
    actor_resolver: App\Infrastructure\Dns\UserActorResolver
    security: { access_checker: App\Infrastructure\Dns\PermissionSetChecker }
    secrets: { box: doctrine_encrypt }
```

### Calling from a command handler

```php
final readonly class CreateDnsRecordHandler
{
    public function __construct(private DnsRecordServiceInterface $records) {}

    public function __invoke(CreateDnsRecord $command): RecordWriteResult
    {
        // Not inside a transaction or a write unit: the kit calls Cloudflare, then runs its own short unit.
        return $this->records->create(
            DnsCommandContext::forActor(new TenantRef($command->accountId), new ActorRef($command->userId), new IdempotencyKey($command->submitId)),
            new ConnectionId($command->connectionId),
            new ProviderZoneId($command->zoneId),
            new RecordInput(new RecordName($command->fqdn), RecordContent::of(RecordType::from($command->type), $command->content), new Ttl($command->ttl), $command->proxied),
        );
    }
}
```

Map the kit's events to your bus with a listener on the event classes ([Events and audit](#events-and-audit)).

## Contexts and idempotency

- `DnsCommandContext::forActor($tenant, $actor, $key)`: a person's call (gate + access checker).
- `DnsCommandContext::system($tenant, $actor)`: console and jobs only (gate kept, person check skipped). Never build it
  from a request.
- Idempotency key (`IdempotencyKey`, 8-64 characters of `A-Za-z0-9._:-`, the host application: one per dialog submit): a repeat
  returns the stored outcome without a provider call (`replayed: true`, ids only); see
  [CONCURRENCY.md](CONCURRENCY.md#idempotency).

## Errors

Every failure is a `DnsKitException` with `errorCode()`, `httpStatus()` and `translationKey()` (domain
`NowoDnsKitBundle`); messages are static and never hold a token or a provider message.

| Code | Exception | HTTP | When |
| --- | --- | --- | --- |
| `DNS_001` | `DnsValidationException` (`reason`) | 422 | bad input, provider 4xx (`provider_refused`) |
| `DNS_002` | `DnsNotFoundException` | 404 | unknown or foreign connection / zone / record |
| `DNS_003` | `DnsAccessDeniedException` (`reason` permission / plan) | 403 | checker or gate |
| `DNS_004` | `DnsAuthenticationException` | 422 | token invalid / expired / revoked (connection marked invalid) |
| `DNS_005` | `DnsScopeMissingException` (`scope`) | 403 | the token lacks a permission |
| `DNS_006` | `DnsRateLimitedException` (`retryAfterSeconds`) | 429 | answer with `Retry-After` |
| `DNS_007` | `DnsAlreadyExistsException` | 409 | exists and is not ours |
| `DNS_008` | `DnsProviderUnavailableException` (`reason`) | 502 | 5xx, transport, guard, redirect, kill switch |
| `DNS_009` | `DnsProviderResponseException` | 502 | malformed or unexpected answer |
| `DNS_010` | `StaleDnsRecordException` | 409 | version changed |
| `DNS_011` | `ZoneDeletionNotConfirmedException` | 422 | typed name differs |
| `DNS_012` | `DnsLimitExceededException` | 422 | connections per tenant |
| `DNS_013` | `DnsSecretUnsealException` | 500 | the stored token does not open (needs a new token) |
| `DNS_014` | `DnsSecretKeyUnavailableException` | 500 | the key is not configured (connection kept) |
| `DNS_015` | `DnsWriteInProgressException` | 409 | the same idempotency key is still running |

Lock conflicts are transaction-doctrine's `ConcurrencyConflict` (`CONFLICT_001` / `CONFLICT_002`).

## Events and audit

Dispatched after the kit's unit (event name = class, `Infrastructure\Symfony\Event\DnsKitEvents`):
`DnsConnectionAdded`, `DnsConnectionTokenReplaced` (`previousLast4`, `newLast4`), `DnsConnectionRelabelled`,
`DnsConnectionRemoved`, `DnsConnectionChecked` (status, scope states), `DnsZoneCreated` (name servers,
`alreadyExisted`), `DnsZoneDeleted` (`alreadyGone`), `DnsRecordCreated`, `DnsRecordUpdated` (`changedFields`,
`previous`), `DnsRecordDeleted`. Record events carry `DnsRecordValues`: content in clear except TXT, always
`sha256:<hex>` (Q-DNS-6). `snapshotSynced` is false when the provider changed but the kit's unit did not commit.

```php
#[AsEventListener]
public function onRecordCreated(DnsRecordCreated $event): void
{
    $this->bus->dispatch(new DnsRecordWasCreated($event->tenant->value, $event->zoneId->value, $event->recordId->value));
}
```

Each event also becomes a `DnsAuditEntry` (`dns.connection.added`, `dns.zone.deleted`, `dns.record.updated`, …) sent to
`DnsAuditSinkInterface`; an audit failure is logged, or rethrown with `audit.fail_mode: strict`.

## Snapshot and refresh

With `snapshot.enabled: true` ([CONFIGURATION.md](CONFIGURATION.md#snapshot-and-refresh-020)):

```php
use Nowo\DnsKitBundle\Application\DnsSnapshotReaderInterface;
use Nowo\DnsKitBundle\Application\DnsSnapshotRefresherInterface;
use Nowo\DnsKitBundle\Domain\Dto\PageRequest;
use Nowo\DnsKitBundle\Domain\Dto\RecordFilter;
use Nowo\DnsKitBundle\Domain\Dto\ZoneFilter;

// A web action: record the request and answer 202 at once (never a refresh inside the request).
$refresher->request($context, $connectionId);

// Pages: read the stored snapshot (View; tenant-scoped; no provider call).
$zones   = $reader->zones($context, new ZoneFilter(search: 'shop', expiringWithinDays: 30), new PageRequest(1, 50));
$zone    = $reader->zone($context, $zones->items[0]->id);                 // ZoneSnapshotView (gaps, tombstone, version)
$records = $reader->records($context, $zone->id, new RecordFilter(RecordType::TXT));
$states  = $reader->connectionStates($context);                           // connection id => RefreshStateView

// A stale form is refused before any provider call.
$records->delete($context, $connectionId, $zone->providerZoneId, $recordId, $recordView->version);
```

- **Who runs a refresh**: the Messenger handler (`RefreshDnsConnection`, route it to an async transport), the
  Scheduler bridge (`refresh.scheduler`), or `nowo:dns-kit:refresh`. `refreshNow()` is for those runners only.
- **What a run does**: takes the connection's lease (another run is skipped), fetches zones, enrichments and records
  paced at `outbound.max_requests_per_second`, applies them zone by zone, sweeps what disappeared (records deleted,
  zones kept as tombstones for `snapshot.tombstone_days`) and records the result; a failure keeps the snapshot and
  stores the code, time and phase (`RefreshStateView`; 0.3.1: also the exception class and a static reason).
- **What a run skips** (0.3.1): records of types the kit does not manage, objects it cannot read and optional
  sections the token may not read never fail the run; they are counted in `SnapshotWarning`s on each zone
  (`ZoneSnapshotView::$warnings`), on `RefreshReport::$warnings` and on the `DnsSnapshotRefreshed` event, for
  example "skipped 3 records of type NS" (`record_type_unsupported`, `recordType: 'NS'`, `count: 3`). Skipped
  objects are not in the snapshot, so a page shows fewer zones or records than the provider holds. See
  [CLOUDFLARE.md](CLOUDFLARE.md#what-a-refresh-reads-and-skips-031).
- **After a write**: the write updates the snapshot in its own unit and requests a debounced follow-up refresh (not
  for a connection being removed: no row is written for it).
- **Removing a connection** (snapshot on) only marks it `removing` (it is gone everywhere at once) and hands the
  chunked purge of its snapshot and row to `PurgeDnsConnection` (Messenger) or, without Messenger, to
  `nowo:dns-kit:connection:purge` / the Scheduler bridge; `connection:remove` in the console purges right away.
- **DDD hosts** read through `DnsSnapshotReaderInterface`; the entities `Infrastructure\Doctrine\SnapshotEntity\*`
  are a read-only mapping for schema tools and standard hosts' own queries.

## Pages

`ui.enabled: true` and the routes imported ([CONFIGURATION.md](CONFIGURATION.md#pages-020)) give, under
`ui.path_prefix` (default `/dns`):

| Route | Page | Permission |
| --- | --- | --- |
| `nowo_dns_kit_connections` | connections, their refresh state (last success, last error code and time, pending, stale) | View |
| `nowo_dns_kit_connection_new` | add a connection; *Test connection* checks the token without storing it | ManageConnections |
| `nowo_dns_kit_connection_edit` / `_token` | rename / replace the token (version checked) | ManageConnections |
| `nowo_dns_kit_connection_check` / `_remove` (POST) | check the token again / remove (version) | ManageConnections |
| `nowo_dns_kit_connection_refresh` (POST) | request a refresh: **202** | View |
| `nowo_dns_kit_zones` | zones: search, connection, status, expiring in 30 days, deleted; flags | View |
| `nowo_dns_kit_zone` | a zone's facts and records (search, type); *Open in Cloudflare* | View |

No signed-in user ⇒ your firewall's login or 401; a gated tenant ⇒ 403 "not included in your plan"; a refused
permission ⇒ 403; an unknown or foreign id, or a connection / zone / record the person may not view ⇒ 404; every POST carries its CSRF token. The pages use UiKit's layout
(`ui.layout` to choose another one) and the `NowoDnsKitBundle` translations (10 locales).

### Overriding templates (REQ-TWIG-001)

The pages render through the Twig namespace `@NowoDnsKitBundle` (0.3.0), registered only when `ui.enabled` is true
([CONFIGURATION.md](CONFIGURATION.md#pages-020)). Prefer upgrade-safe customisation first: `ui.layout` points the pages
at your own layout, and UiKit's look-and-feel configuration styles them, so new package versions keep shipping their
page fixes. Override a template only when that is not enough:

1. Pick the `<subpath>` from the table below.
2. Create `templates/bundles/NowoDnsKitBundle/<subpath>` in your application (same file name).
3. Clear the cache (`php bin/console cache:clear`).

An application file at the override path **always wins** and **will not pick up vendor changes** for that path until
you delete it or merge the new vendor file (`vendor/nowo-tech/dns-kit-bundle/src/Resources/views/<subpath>`) into it.
Prefer overriding a partial over a whole page. Inside an override, `{% extends '@!NowoDnsKitBundle/<subpath>' %}`
reaches the vendor copy.

| `<subpath>` | Purpose |
| --- | --- |
| `connections.html.twig` | Connections list with their refresh state and row actions |
| `connection_form.html.twig` | Add a connection, rename it, replace its token |
| `zones.html.twig` | Zones of the tenant from the snapshot |
| `zone.html.twig` | One zone's facts and records |
| `_notice.html.twig` | Notice above a list (success / error) |
| `_truncated.html.twig` | Warning when a filtered list was cut at the scan cap |

`@NowoDnsKit/...` (the 0.2.x name, Symfony's default for the bundle) still resolves and is **deprecated**: it is
removed in 1.0.0. Paths you registered for it (`twig.paths`, a custom `twig.default_path`) are also searched for
`@NowoDnsKitBundle/...`. See [UPGRADING.md](UPGRADING.md#to-030).

### Access-check events

Every person check (pages and services) dispatches a **chain** of events after your access checker answered: the
connection event always, then the zone event when the check names a zone, then the record event when it names a
record. Each level starts from the previous level's decision; **a deny at any level wins** and ends the chain, so a
`CONNECTION_ACCESS_CHECK` deny also blocks every zone and record read or write of that connection:

```php
use Nowo\DnsKitBundle\Infrastructure\Symfony\Event\DnsKitEvents;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Event\ZoneAccessCheckEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener(DnsKitEvents::ZONE_ACCESS_CHECK)]
public function onZone(ZoneAccessCheckEvent $event): void
{
    if ($event->subject?->zone?->value === 'locked-zone-id') {
        $event->deny();   // a deny wins over any grant
    }
}
```

`CONNECTION_ACCESS_CHECK` (a connection or the whole area), `ZONE_ACCESS_CHECK`, `RECORD_ACCESS_CHECK`; each carries
the permission, tenant, actor, subject and the decision so far (`defaultGranted`).

**Lists are filtered per object** with the same chain (`View`): `DnsConnectionServiceInterface::list()` and the
reader leave out connections, zones and records the person may not view. Connection denies are applied in the zone
query (exact totals); zone and record denies are checked on the rows of the returned page (at most 200 checks per
page), so on an unfiltered list such hidden rows still count in `SnapshotPage::$total` and a page may hold fewer rows
than its size. With a narrowing filter (search, status, expiry, record type) the reader checks the matches first and
reads them only as far as the requested page needs (0.2.1): `SnapshotPage::$total` then counts only rows the person
may view, so a total never tells whether a hidden row contains a text. The total is exact only when the read ended
without filling the page plus one row; otherwise `SnapshotPage::$exactTotal` is false and `total` is a lower bound
made only of the request and the returned page (offset + rows shown, + 1 when another permitted row was found)
that only tells whether a next page exists (`hasMore()`), and the pages show previous / next without "of N". Paging works up to `DnsSnapshotReader::SEARCH_SCAN` (2000) matches; past that
`SnapshotPage::$truncated` is true and the pages show "More than 2000 matches… refine the search or the filters".
A connection filter on a hidden connection lists nothing, like one on an unknown connection. A filtered page costs
at most 10 queries and 2000 access checks: hosts may want to rate-limit the filtered list pages.

**Hidden objects are "not found"** (0.2.1): when the person holds the permission but a listener or checker refuses
it on a connection, zone or record they may not even view (`View` on that object refused too), every service and page
answers `DNS_002` / 404, like an unknown id (the reader's `zone()` / `records()`, the live lists, the zone and record
writes, refresh requests). A refusal on an object the person can view (a listener that blocks only writes) stays
`DNS_003` / 403, as do the tenant gate (`plan`) and a refused permission as such. The live lists (`DnsZoneServiceInterface::listLive()`,
`DnsRecordServiceInterface::listLive()`) leave out denied zones and records too; their `Page::$total` is the
provider's own count. A connection being removed is not listed at all.

## Console reference

| Command | What | Exit |
| --- | --- | --- |
| `nowo:dns-kit:connection:add <label> [--provider] [--tenant] [--actor]` | checks and stores a token read from a hidden prompt or the first line of STDIN | 0 / 1 with the code |
| `nowo:dns-kit:connection:list [--tenant]` | id, label, provider, `****last4`, statuses, version | 0 / 1 |
| `nowo:dns-kit:connection:check <id> [--tenant]` | re-checks a stored token, prints the scopes | 0 / 1 |
| `nowo:dns-kit:connection:remove <id> --expected-version=N [--tenant]` | removes a connection (with the snapshot on, purges it at once; a lock conflict on that purge still exits 0 with "purge pending": run `connection:purge`) | 0 / 1 |
| `nowo:dns-kit:zones:list <connection> [--cursor] [--tenant]` | one page of zones, live | 0 / 1 |
| `nowo:dns-kit:secrets:rotate [--batch=100]` | re-seals tokens under the current key | 0 / 1 when some were not re-sealed |
| `nowo:dns-kit:schema-check` | tables and columns in place (the snapshot tables too when enabled) | 0 / 1 |
| `nowo:dns-kit:refresh [<id>] [--tenant] [--all] [--requested]` (0.2.0) | runs refreshes now: one connection, a tenant, every connection (`--all`), or those with a pending request | 0 / 1 when a run failed |
| `nowo:dns-kit:snapshot:purge` (0.2.0) | deletes tombstones older than `snapshot.tombstone_days` | 0 / 1 on a lock conflict |
| `nowo:dns-kit:connection:purge` (0.2.0) | finishes interrupted connection removals | 0 / 1 on a lock conflict |
| `nowo:dns-kit:tenant:erase <tenant> --force` (0.2.0) | deletes every row of a tenant, in chunks | 0 / 1 |

```bash
printf '%s\n' "$CLOUDFLARE_TOKEN" | bin/console nowo:dns-kit:connection:add "Main" --tenant=acme --actor=ops --no-interaction
```

The console runs as a system context for `--tenant` (default: the tenant resolver's) and records `--actor` in events.

## Provider contract test kit

A later provider adapter (Route 53, Hetzner, …) proves the same behaviour as the Cloudflare one:

```php
final class Route53ProviderTest extends DnsProviderContractTestCase
{
    protected function createProvider(): DnsProviderInterface { return new Route53DnsProvider(/* recorded / sandbox client */); }
    protected function validToken(): DnsApiToken { return new DnsApiToken(getenv('ROUTE53_SANDBOX_TOKEN') ?: 'recorded_token_0123456789'); }
    protected function invalidToken(): DnsApiToken { return new DnsApiToken('refused_token_0123456789abcdef'); }
    protected function account(): ProviderAccountId { return new ProviderAccountId('sandbox'); }
}
```

It checks the capabilities, an `Invalid` (not thrown) refused token, the account list, the zone and record lifecycle
with `DNS_007` / `DNS_002` signals, a foreign zone and a bad cursor. Tag the adapter `nowo_dns_kit.provider` (or let
autoconfiguration do it).

## Testing your host

`Nowo\DnsKitBundle\Testing\FakeCloudflareApi` is an in-memory Cloudflare API for `MockHttpClient`; replace the kit's
client in your test container and give the guard a static answer:

```yaml
# config/services_test.yaml
services:
    Nowo\DnsKitBundle\Testing\FakeCloudflareApi:
        public: true
        calls: [ { addAccount: ['a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1', 'Acme'] }, { acceptAnyToken: [['a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1']] } ]
    nowo_dns_kit.http_client:
        class: Symfony\Component\HttpClient\MockHttpClient
        arguments: ['@Nowo\DnsKitBundle\Testing\FakeCloudflareApi', 'https://api.cloudflare.com/client/v4/']
    nowo_dns_kit.dns_lookup:
        class: Nowo\DnsKitBundle\Testing\StaticDnsLookup
```

`queue()` injects 429, 5xx, redirects or malformed answers; `requests` records every call.

# DNS kit bundle (DnsKitBundle). Contract v0.1

Status 2026-12-02: **v0.1, accepted.** The owner accepted Q-DNS-1..14 as recommended ([QUESTIONS.md](QUESTIONS.md),
section "Answers"); the host application cross-checked the contract and agreed, and asked that the BIND export (Q-DNS-3 b)
stay documented as a later option ([ROADMAP.md](ROADMAP.md)). Requested by the host application, spec
`270-cloudflare-domains` (branch `release/1.185.0`, commit `9a3906d7a`), tasks T001 (block A) and T007 (block B). The
0.1.0 build (slice S1) follows this text; its deviations, with their reasons, are listed in
[section 24](#24-010-build-deviations); the 0.2.0 build (slice S2) follows it too, with the deviations of
[section 25](#25-020-build-deviations). The owner registers the package on Packagist before the first tag.

Anything marked **(to verify against the Cloudflare docs)** comes from memory of the Cloudflare API v4 and must be
checked against the current reference before S1 is built. Nothing here was browsed.

## Table of contents

- [Summary (10 lines)](#summary-10-lines)
- [Sources read for this contract](#sources-read-for-this-contract)
- [0. Findings that shaped the contract](#0-findings-that-shaped-the-contract)
- [1. Purpose and non-goals](#1-purpose-and-non-goals)
- [2. Package](#2-package)
- [3. Shape](#3-shape)
- [4. Layout and architecture rules (REQ-ARCH-001, REQ-ARCH-002)](#4-layout-and-architecture-rules-req-arch-001-req-arch-002)
- [5. Domain model](#5-domain-model)
  - [5.1 Value objects (`Domain\Value`, `final readonly`, validated in the constructor, regexes anchored with `/D`)](#51-value-objects-domainvalue-final-readonly-validated-in-the-constructor-regexes-anchored-with-d)
  - [5.2 DTOs (`Domain\Dto`, `final readonly`, scalars / VOs / enums / lists only)](#52-dtos-domaindto-final-readonly-scalars--vos--enums--lists-only)
  - [5.3 Enums and record content rules](#53-enums-and-record-content-rules)
  - [5.4 Exceptions (`Domain\Exception`, base `DnsKitException`; static English messages, never the token, never a raw provider body)](#54-exceptions-domainexception-base-dnskitexception-static-english-messages-never-the-token-never-a-raw-provider-body)
- [6. Storage](#6-storage)
  - [6.1 Conventions](#61-conventions)
  - [6.2 Tables](#62-tables)
- [7. Ports](#7-ports)
  - [7.1 Provider port](#71-provider-port)
  - [7.2 Cloudflare adapter (`Infrastructure\Cloudflare`)](#72-cloudflare-adapter-infrastructurecloudflare)
  - [7.3 Host ports](#73-host-ports)
- [8. Application services (all take a `DnsCommandContext`)](#8-application-services-all-take-a-dnscommandcontext)
- [9. Snapshot and refresh (0.2.0)](#9-snapshot-and-refresh-020)
  - [9.1 Triggers](#91-triggers)
  - [9.2 Run (one connection)](#92-run-one-connection)
  - [9.3 Retention (Q-DNS-10)](#93-retention-q-dns-10)
- [10. Concurrency (REQ-RUNTIME-003)](#10-concurrency-req-runtime-003)
- [11. Write algorithms](#11-write-algorithms)
  - [11.1 Common](#111-common)
  - [11.2 Idempotency (REQ-RUNTIME-003 rule 7)](#112-idempotency-req-runtime-003-rule-7)
  - [11.3 Proxied (Q-DNS-4)](#113-proxied-q-dns-4)
  - [11.4 Zone delete (Q-DNS-3)](#114-zone-delete-q-dns-3)
- [12. Token handling and redaction](#12-token-handling-and-redaction)
  - [12.1 Input](#121-input)
  - [12.2 At rest](#122-at-rest)
  - [12.3 Never in output](#123-never-in-output)
- [13. Events and audit](#13-events-and-audit)
- [14. Outbound policy (REQ-RUNTIME-001, SSRF)](#14-outbound-policy-req-runtime-001-ssrf)
- [15. Configuration and SETTINGS (REQ-SF-006, REQ-RUNTIME-004)](#15-configuration-and-settings-req-sf-006-req-runtime-004)
- [16. Access and UI (REQ-UI-002; 0.2.0, optional)](#16-access-and-ui-req-ui-002-020-optional)
- [17. Standard vs DDD host (REQ-ARCH-001)](#17-standard-vs-ddd-host-req-arch-001)
- [18. Worker mode (REQ-RUNTIME-002)](#18-worker-mode-req-runtime-002)
- [19. Test plan (100 % PHP coverage, PHPStan max, no live network)](#19-test-plan-100--php-coverage-phpstan-max-no-live-network)
- [20. Version plan](#20-version-plan)
- [21. Docs set](#21-docs-set)
- [22. Risks](#22-risks)
- [23. The host application conflicts and notes (relay to the host application)](#23-the-host-application-conflicts-and-notes-relay-to-the-host-application)
- [24. 0.1.0 build deviations](#24-010-build-deviations)
- [25. 0.2.0 build deviations](#25-020-build-deviations)

## Summary (10 lines)

1. A tenant-scoped DNS management kit: per-tenant **connections** (label + encrypted API token) to a DNS provider, a provider-neutral `DnsProviderInterface` port, and a **Cloudflare** adapter first.
2. Port: `verifyToken`, `listAccounts`, `listZones`, `listRecords`, `createZone` (returns nameservers), `deleteZone`, `createRecord`, `updateRecord`, `deleteRecord`; framework-free DTOs; record types A, AAAA, CNAME, TXT, MX, CAA, SRV with ttl, proxied, priority.
3. Every row carries `tenant_id` (opaque, exact, binary NO PAD); every lookup is `(tenant_id, id)`; a foreign id answers "not found", never "forbidden".
4. Tokens: Cloudflare API tokens only (global key refused); sealed with AEAD bound to tenant + connection through `DnsSecretBoxInterface` (DoctrineEncrypt bridge for the host application, sodium default); only `last4` is ever readable; no env fallback.
5. Outbound only to the constant `https://api.cloudflare.com/client/v4/`, through OutboundUrlGuard (IP pin, no redirects), timeouts, size caps, 429 backoff (sleep only in console / Messenger, never in a web request).
6. Writes call the provider **outside** any transaction or lock, then update the snapshot in one short write unit; events (ids, action, record type, TXT content hashed) go out after that.
7. Snapshot (0.2.0): per-connection zones and records, refreshed by a leased, chunked, fetch-first job; a failed refresh keeps the last snapshot and records the error code and time; refresh never reverts a newer write.
8. Host ports: `DnsAccessCheckerInterface` (view / create / edit / delete / connections per tenant), `DnsTenantGateInterface` (plan module, also for the actor-less refresh), `DnsTenantResolverInterface`, `DnsActorResolverInterface`, `DnsKitSettingsProviderInterface` (REQ-RUNTIME-004).
9. Zone delete needs the typed zone name in the service call (not only in the UI); deleted zones stay as snapshot tombstones for 30 days.
10. 0.1.0 = port + Cloudflare adapter + connections + access + events (immediate audit: secrets surface); 0.2.0 = snapshot + refresh + optional read-only UiKit UI; 1.0.0 after `bundle-req-audit` 100 % and SEC-004.

## Sources read for this contract

| Source | Version read | What was read |
| --- | --- | --- |
| host application spec 270 | `git show 9a3906d7a:specs/270-cloudflare-domains/{spec,tasks}.md` (not checked out) | Clarifications, FR-001..013, SC-001..004, block A/B/C tasks |
| host application request (relayed by the owner, 2026-11-30) | brief | Port methods, tenancy, token, snapshot, outbound, events, host ports, usual rules |
| House rules | `bundles/BUNDLES_FULL_SPECS_DETAILS.md` | REQ-ARCH-001 (rules 1–8), REQ-RUNTIME-001/002/003 (rules 1–9), REQ-RUNTIME-004 (rules 1–9, waves), REQ-UI-002, REQ-SEC-001..006, REQ-GIT-001/002 |
| CurrencyKit contract | `.uic-work/currencykit-1119/CONTRACT.md` | Format model: findings, package, layout, DBAL storage, guarded fetcher, concurrency table, worker, both hosts, slices, questions |
| CrmKit | `.uic-work/sf82-sweep/CrmKitBundle` (2026-11-27): `docs/CONTRACT.md` §14 / §26, `docs/design/HUBSPOT_IMPORT.md`, `src/Domain/Port/*`, `src/Domain/Value/{HubSpotToken,SecretContext}.php` | Tenant model (`TenantRef`), `CrmAccessCheckerInterface::isGranted(permission, tenant, subject)`, actor resolver, post-commit event buffer, sealed token + last 4, `CrmSecretBoxInterface` with AAD context, DoctrineEncrypt bridge chosen for the host application (Q-H4), 404 on denial |
| Dependency tags (local clones, 2026-11-30) | — | OutboundUrlGuard `v1.5.0` (`RuntimeOutboundUrlGuard::httpClientOptions()`), DoctrineEncrypt `v2.15.1`, TransactionDoctrine `v1.10.1`, TransactionContract `v1.1.0`, runtime-setting-contract `v1.0.0`, UiKit `v2.74.1`, AuditKit `v1.16.0`, InstanceSettings `v1.25.0` |

## 0. Findings that shaped the contract

| # | Finding | Effect |
|---|---|---|
| F1 | `GET /user/tokens/verify` returns the token's id, `status` (`active` / `disabled` / `expired`), `not_before` and `expires_on`, **not** its permission groups (to verify against the Cloudflare docs). Reading the policies needs `GET /user/tokens/{id}`, which needs the extra "API Tokens Read" permission. Account-owned tokens verify at `GET /accounts/{account_id}/tokens/verify` | `verifyToken()` returns a `TokenCheck` whose scopes come from **probes** (read calls with `per_page=5`) plus, when present, the zone objects' `permissions` list (to verify); a scope that cannot be proven is `Unknown`, never `Present` (§7.3, Q-DNS-7). The host application FR-004 assumes verify returns scopes |
| F2 | `POST /zones` needs `account.id` (a token may reach several accounts) and `type` (`full` default) and returns `name_servers` (to verify) | The port gains `listAccounts()`; `createZone()` takes a `ProviderAccountId` (auto-picked when the token sees exactly one account) |
| F3 | SSL mode (`GET /zones/{id}/settings/ssl`) needs "Zone Settings: Read"; registrar expiry (`GET /accounts/{acc}/registrar/registrations/{domain}`; 0.3.1, was `registrar/domains`) needs a registrar read permission. The host application lists only Zone:Read + DNS:Read (+ Edit) | Both are **optional enrichments** in the snapshot; missing scope ⇒ field `null` with reason `scope_missing`, never a failed refresh (Q-DNS-8) |
| F4 | The API rate limit is about 1 200 requests per 5 minutes per user / token, 429 with `Retry-After` (to verify) | Client-side pacing per connection (`outbound.max_requests_per_second`, default 3) + 429 handling; SC-002 (100 zones, 5 000 records, 60 s) costs ≈ 1 + 2 + 100 (+ 100 SSL + 1 registrar) calls: feasible only with large `per_page` for records (§9.2, risk R3) |
| F5 | The host application FR-005 puts the *Refresh* action under `#[AsWriteUnit]` and refreshes "after each write". A transaction around provider calls breaks REQ-RUNTIME-003 rule 9 (no HTTP under a lock); a 60 s refresh in a web request breaks REQ-RUNTIME-001 / worker mode | Refresh = fetch first (no transaction), then chunked short units; the web action **enqueues** (`RefreshDnsConnection` Messenger message) and answers at once (Q-DNS-9) |
| F6 | A provider write is not transactional with the database; a write-unit replay must never call Cloudflare twice | Provider call first, outside the unit; the unit only updates the snapshot; idempotent retries via "already exists" mapping (§11.2) |
| F7 | Cloudflare has no conditional update (no ETag / If-Match) on DNS records (to verify) | Stale-form detection is local (`version` of the snapshot row); provider-side last writer wins; documented (risk R5) |
| F8 | The global API key (37 hex characters, sent with `X-Auth-Email` / `X-Auth-Key`) gives full account access | Only `Authorization: Bearer`; a value matching `^[0-9a-f]{37}$` is refused before any call with a translated hint (§12.1) |
| F9 | REQ-RUNTIME-004 covers env-style settings; tenant tokens are tenant data | Tokens are never settings and never come from env (the host application: "no env fallback"); only kit-wide knobs go through the settings port (§15) |

## 1. Purpose and non-goals

**Purpose.** Let a multi-tenant Symfony host (the host application first) connect provider accounts per tenant, list and change
DNS zones and records through one port, show them from a stored snapshot without calling the provider on page load,
and audit every change with ids, never secrets.

**Non-goals (0.x):** buying, transferring or renewing domains; registrar contact data; DNSSEC, page rules, firewall,
Workers, SSL settings **writes** (SSL mode is read-only, optional); bulk zone-file import / export UI; automatic
SPF / DKIM / DMARC fixes (the host application follow-up); an instance-wide view across tenants; providers other than Cloudflare
(the port allows them; Q-DNS-5); Cloudflare global API keys; OAuth.

## 2. Package

| Item | Proposal |
|---|---|
| Name | `DnsKitBundle`, Composer `nowo-tech/dns-kit-bundle`, GitHub `nowo-tech/DnsKitBundle` (public, MIT; Q-DNS-1) |
| Namespace / class | `Nowo\DnsKitBundle` / `NowoDnsKitBundle`; config root `nowo_dns_kit`; Twig `@NowoDnsKitBundle` (0.3.0; `@NowoDnsKit`, the 0.2.x name, deprecated until 1.0.0); translation domain `NowoDnsKitBundle` (en, es, ca, eu, gl, fr, pt) |
| PHP / Symfony | `>=8.2`; `^7.4 \|\| ^8.0` (8.2 only after 8.2.0 stable); demos Symfony 7.4 + 8.1 on FrankenPHP worker |
| Runtime deps | `doctrine/dbal ^3.8.2 \|\| ^4.0`, `doctrine/orm ^3` (read-only mapping), `doctrine/doctrine-bundle`, `symfony/{framework-bundle,http-kernel,config,dependency-injection,event-dispatcher,http-client,clock,uid,console}`, `psr/log`, `psr/clock`, `nowo-tech/transaction-contract ^1.1`, `nowo-tech/transaction-doctrine ^1.10`, `nowo-tech/outbound-url-guard-bundle ^1.5`, `ext-sodium`, `ext-intl` (IDN), `ext-json` |
| Suggest | `nowo-tech/doctrine-encrypt-bundle ^2.15` (secret box bridge), `symfony/messenger` (queued refresh), `symfony/scheduler`, `symfony/security-bundle` + `nowo-tech/ui-kit-bundle` + `nowo-tech/form-kit-bundle` (UI), `nowo-tech/audit-kit-bundle` (audit bridge), `nowo-tech/runtime-setting-contract` (settings source), `nowo-tech/http-log-bundle` |
| Not used | No Cloudflare SDK (one thin client, recorded fixtures), no JS framework, no global key, no OAuth |
| First tag | 0.1.0 after S1 and an **immediate** audit (secrets, SSRF, tenant isolation); 1.0.0 after `bundle-req-audit` 100 % + SEC-004 |

## 3. Shape

```
                                   Host application
 ports ──────────────────────────────────────────────────────────────────────────────────────
 DnsAccessChecker · DnsTenantGate · DnsTenantResolver · DnsActorResolver · DnsSecretBox
 DnsKitSettingsProvider · DnsAuditSink · Clock (PSR-20) · DnsProvider* (tagged)
 ────────────────────────────────────────────────────────────────────────────────────────────
 Presentation (opt-in, 0.2.0)                   Bridges (auto when installed, can be switched off)
   UiKit read-only list / detail, connections     DoctrineEncrypt · AuditKit · Messenger · Scheduler
                                                  runtime-setting-contract · HttpLog (call names)
 ────────────────────────────────────────────────────────────────────────────────────────────
 Application   DnsConnectionService · DnsZoneService · DnsRecordService · DnsSnapshotRefresher (0.2)
               DnsSnapshotReader (0.2) · DnsKitGuard · ProviderRegistry
 Domain        VOs · DTOs · enums · ports · events · exceptions (plain PHP)
 Infra         Cloudflare\{CloudflareDnsProvider, CloudflareClient, CloudflareMapper, ErrorMapper}
               Dbal\ stores + write units · Sodium secret box · Symfony DI / config / console
```

The bundle owns connections, the token seal, the provider adapter, the snapshot, the write rules and the optional UI.
The host owns tenants, users, permissions, the plan gate, the audit store, the schedule and its own pages.

## 4. Layout and architecture rules (REQ-ARCH-001, REQ-ARCH-002)

```
src/Domain/{Model,Value,Dto,Enum,Port,Event,Exception}/   plain PHP, no Symfony / Doctrine / HTTP types
src/Application/                                         services, guard, registry (ports only)
src/Infrastructure/Cloudflare/                           client, adapter, mapper, error mapper
src/Infrastructure/Dbal/                                 stores, write units, schema listener (exact columns)
src/Infrastructure/Doctrine/                             read-only entities + XML mapping + attribute twins
src/Infrastructure/Secret/                               SodiumDnsSecretBox
src/Infrastructure/Symfony/                              DI, config tree, commands, Messenger handler, UI, security
src/Bridge/{DoctrineEncrypt,AuditKit,RuntimeSetting,Scheduler,HttpLog}/
```

- Deptrac (REQ-ARCH-002) + `tests/Architecture/LayerDependencyTest`: Domain imports nothing outside PHP; Application
  depends on ports; only `Infrastructure\Cloudflare` imports `HttpClientInterface`; only bridges import optional
  packages; no `persist(`, `flush(`, `clear(`, `resetManager(` in `src/`.
- Public surface = interfaces + `final readonly` VOs / DTOs + enums. Nothing for the host to extend; entities are
  bundle-owned and referenced by id.

## 5. Domain model

### 5.1 Value objects (`Domain\Value`, `final readonly`, validated in the constructor, regexes anchored with `/D`)

| VO | Rule |
|---|---|
| `TenantRef` | Opaque host id, `^[\x21-\x7E]{1,128}$`, exact (no trim, no case folding). The host application: its billing-account id (organization or personal account) |
| `ActorRef` | `^[\x21-\x7E]{1,128}$`, exact; `null` for system runs (scheduled refresh) |
| `ConnectionId`, `ZoneSnapshotId`, `RecordSnapshotId` | UUIDv7 strings (bundle ids) |
| `ProviderKey` | `^[a-z][a-z0-9_]{0,31}$` (`cloudflare`) |
| `ProviderAccountId`, `ProviderZoneId`, `ProviderRecordId` | Provider ids; Cloudflare: `^[0-9a-f]{32}$` (to verify); validated by the adapter's `idPattern()` |
| `ConnectionLabel` | 1–80 chars, NFC, no control / format / bidi characters; `labelKey` = lower-cased NFC for the unique key |
| `DnsApiToken` | `#[\SensitiveParameter]` everywhere; `^[\x21-\x7E]{20,512}$`; refuses `^[0-9a-f]{37}$` (global key, F8); plaintext held in a generator frame (CrmKit `HubSpotToken` pattern); `reveal()` used only by the client; `last4()`; `__debugInfo`, `__serialize`, `__toString`, `jsonSerialize` redact; `__clone` throws; never a property of any DTO, event or exception |
| `ZoneName` | FQDN without trailing dot, ASCII (IDN through `idn_to_ascii` UTS #46 non-transitional), lower case, ≤ 253, labels ≤ 63, `^[a-z0-9-]` labels, at least two labels; `unicode()` for display |
| `RecordName` | `@` or relative name or FQDN inside the zone, normalised to FQDN; wildcard `*` allowed as the left-most label only; SRV names must match `_service._proto.name` |
| `Ttl` | `1` (automatic) or 60–86400 (30 allowed only when the adapter reports `minTtl = 30`; to verify: Enterprise) |
| `Priority` | 0–65535 (MX, SRV) |
| `RecordContent` | Per type (§5.3); ≤ 4096 bytes; no control characters except in TXT escapes (to verify TXT limit: 2048 chars per content string) |
| `ContentFingerprint` | `sha256:` + hex of the content bytes (TXT in events and audit, §13) |

### 5.2 DTOs (`Domain\Dto`, `final readonly`, scalars / VOs / enums / lists only)

```php
final readonly class TokenCheck {
    public TokenStatus $status;              // Active | Disabled | Expired | Invalid
    public ?string $providerTokenId;         // Cloudflare token id (not secret), null if unknown
    public ?\DateTimeImmutable $expiresOn;
    public ?\DateTimeImmutable $notBefore;
    /** @var array<string, ScopeState> */    // key: DnsScope->value; ScopeState: Present | Missing | Unknown
    public array $scopes;
    /** @var list<ProviderAccount> */
    public array $accounts;
    public \DateTimeImmutable $checkedAt;
}
final readonly class ProviderAccount { public ProviderAccountId $id; public string $name; }
final readonly class Zone {
    public ProviderZoneId $id; public ZoneName $name; public ZoneStatus $status; public bool $paused;
    public ZoneType $type; public ?string $planName;
    /** @var list<string> */ public array $nameServers;          // assigned
    /** @var list<string> */ public array $originalNameServers;
    public ?string $originalRegistrar; public ProviderAccountId $accountId; public ?string $accountName;
    public ?\DateTimeImmutable $createdOn; public ?\DateTimeImmutable $modifiedOn; public ?\DateTimeImmutable $activatedOn;
}
final readonly class ZoneDetails { public Zone $zone; public ?SslMode $sslMode; public ?\DateTimeImmutable $registrarExpiresOn;
    /** @var array<string, EnrichmentGap> */ public array $gaps; }   // e.g. ['ssl_mode' => ScopeMissing]
final readonly class DnsRecord {
    public ProviderRecordId $id; public ProviderZoneId $zoneId; public RecordType $type; public RecordName $name;
    public RecordContent $content; public Ttl $ttl; public ?bool $proxied; public bool $proxiable;
    public ?Priority $priority; public ?string $comment; public ?\DateTimeImmutable $modifiedOn;
}
final readonly class RecordInput {                      // create and full update (PUT semantics in the bundle)
    public RecordType $type; public RecordName $name; public RecordContent $content; public Ttl $ttl;
    public ?bool $proxied;                              // required for A / AAAA / CNAME when the provider supports proxying; else null
    public ?Priority $priority;                         // required for MX / SRV, else null
    public ?string $comment;                            // ≤ 100 chars (to verify), plain text
}
final readonly class RecordPatch { public ?RecordContent $content; public ?Ttl $ttl; public ?bool $proxied;
    public ?Priority $priority; public ?string $comment; }   // FR-009: content, TTL, proxied, priority; type and name immutable
final readonly class CreatedZone { public Zone $zone; /** @var list<string> */ public array $nameServers; }
final readonly class Page { /** @var list<Zone|DnsRecord> */ public array $items; public ?string $nextCursor; }
final readonly class ZoneDeletion { public ZoneName $typedName; }   // must equal the zone name (§11.4)
final readonly class ProviderCapabilities { public bool $proxying; public int $minTtl; /** @var list<RecordType> */ public array $recordTypes;
    public int $maxPerPageZones; public int $maxPerPageRecords; }
```

### 5.3 Enums and record content rules

`RecordType { A; AAAA; CNAME; TXT; MX; CAA; SRV }`, `ZoneStatus { Active; Pending; Initializing; Moved; Deleted;
Deactivated; ReadOnly; Unknown }` (to verify the list), `ZoneType { Full; Partial; Secondary; Unknown }`,
`SslMode { Off; Flexible; Full; Strict; Unknown }`, `TokenStatus`, `ScopeState`, `DnsScope { ZoneRead; ZoneEdit;
DnsRead; DnsEdit; ZoneSettingsRead; RegistrarRead; AccountRead }`, `DnsPermission { View; Create; Edit; Delete;
ManageConnections }`, `DnsAction { ConnectionAdded; TokenReplaced; ConnectionRelabelled; ConnectionRemoved;
ConnectionChecked; ZoneCreated; ZoneDeleted; RecordCreated; RecordUpdated; RecordDeleted }`, `RefreshStatus { Never;
Ok; Failed; Running }`.

| Type | Content | Priority | Proxied |
|---|---|---|---|
| A | IPv4 (`filter_var` FILTER_VALIDATE_IP + FLAG_IPV4), no leading zeros | — | yes (proxiable) |
| AAAA | IPv6, compressed canonical form | — | yes |
| CNAME | Hostname (≤ 253), not the zone apex unless the provider flattens (Cloudflare does; to verify) | — | yes |
| TXT | 1–2048 printable UTF-8 characters (to verify limit), quoted by the adapter as the API expects | — | no |
| MX | Hostname | 0–65535 required | no |
| CAA | `flags` 0–255, `tag` `issue` \| `issuewild` \| `iodef`, `value` ≤ 255; sent as `data` (to verify shape) | — | no |
| SRV | `weight`, `port` 0–65535, `target` hostname; name `_service._proto.name`; sent as `data` + `priority` (to verify shape) | 0–65535 required | no |

### 5.4 Exceptions (`Domain\Exception`, base `DnsKitException`; static English messages, never the token, never a raw provider body)

| Exception | When | Code | HTTP (UI / host mapping hint) |
|---|---|---|---|
| `DnsValidationException` | Bad VO / input; provider 400 with a mapped validation code | `DNS_001` | 422 |
| `DnsNotFoundException` | Unknown or **foreign-tenant** connection / zone / record; a connection / zone / record the person may not view (per-object deny with `View` refused too, 0.2.1); provider 404 / "could not route" (`7003`, to verify) | `DNS_002` | 404 |
| `DnsAccessDeniedException` | Tenant gate denied, the permission refused as such, or a per-object deny on an object the person can view | `DNS_003` | 403 (the host application: 403, plan page for the gate) |
| `DnsAuthenticationException` | Token invalid, expired, disabled, revoked (401, `9109` / `10000` / `6003`, to verify) | `DNS_004` | 422 on connection forms; connection marked `invalid` |
| `DnsScopeMissingException` | Provider 403 for a permission the token lacks | `DNS_005` | 403 with the missing `DnsScope` |
| `DnsRateLimitedException` | 429 after the allowed retries; carries `retryAfterSeconds` | `DNS_006` | 429 + `Retry-After` |
| `DnsAlreadyExistsException` | Zone already exists elsewhere (`1061`, to verify) / record identical (`81057` / `81058`, to verify) and not ours (§11.2) | `DNS_007` | 409 (domain conflict, no `X-Conflict-Code`) |
| `DnsProviderUnavailableException` (transient) | 5xx, timeout, transport, DNS failure, guard refusal, 3xx | `DNS_008` | 502 |
| `DnsProviderResponseException` (permanent) | Malformed envelope, size cap, `success: false` with an unmapped code (only the numeric codes are kept) | `DNS_009` | 502 |
| `StaleDnsRecordException` | Snapshot `version` mismatch on edit / delete from a stale form | `DNS_010` | 409 (domain) |
| `ZoneDeletionNotConfirmedException` | `ZoneDeletion::typedName` ≠ zone name | `DNS_011` | 422 |
| `DnsLimitExceededException` | Connections per tenant, zones per connection or records per zone caps | `DNS_012` | 422 / refresh `failed` with that code |
| `DnsSecretUnsealException` | Wrong key, tampering, other context | `DNS_013` | 500 internal; connection shown as "needs a new token" |

Lock conflicts are not wrapped: transaction-doctrine's `ConcurrencyConflict` reaches its responder (`CONFLICT_001` /
`CONFLICT_002`).

## 6. Storage

### 6.1 Conventions

- Prefix `doctrine.table_prefix` (default `nowo_`, REQ-ORM-002), written `<p>`. Connection of
  `doctrine.entity_manager` (default manager). **DBAL writes inside transaction-doctrine write units**; the bundle
  never calls `persist` / `flush` / `clear` / `resetManager` on any EM (REQ-ARCH-001 rule 6, REQ-RUNTIME-003 rule 2).
- Entities (`DnsConnection`, `DnsZoneSnapshot`, `DnsRecordSnapshot`, `DnsRefreshState`) are mapped `read-only` with
  XML (default) and attribute twins so schema tools see them and standard hosts can query them; a test asserts both
  mappings give the same schema.
- Ids UUIDv7 `string(36)`. **Exact-key columns** (`tenant_id`, `provider`, `provider_*_id`, `label_key`, `name_key`,
  `token_key_id`, actor columns) are binary NO PAD (`utf8mb4_0900_bin` MySQL 8, `utf8mb4_nopad_bin` MariaDB) through a
  metadata listener; every row read by key is re-checked with `===` in PHP (REQ-SEC-006, REQ-RUNTIME-003 rule 5).
- Instants `datetime_immutable` UTC, microseconds on `updated_at`. No migrations shipped; reference DDL per platform in
  `docs/INSTALLATION.md` (generated by a test); `nowo:dns-kit:schema-check`.
- No foreign keys to host tables. Bundle FKs: snapshot rows → connection `ON DELETE CASCADE` is **not** used (large
  deletes are chunked, §10); FKs are declared without cascade for integrity only.

### 6.2 Tables

| Table | Columns (beyond `id`) | Keys | Version |
|---|---|---|---|
| `<p>dns_connection` | `tenant_id` (128), `provider` (32), `label` (80), `label_key` (80), `token_sealed` (text), `token_key_id` (16), `token_last4` (4), `provider_token_id` (32) NULL, `token_status` (16), `token_expires_on` NULL, `scopes` (json map scope ⇒ state), `accounts` (json list ≤ 50 `{id,name}`), `checked_at` NULL, `status` (`active` \| `invalid` \| `removing`), `created_by` NULL, `created_at`, `updated_by` NULL, `updated_at`, `version` | **unique `(tenant_id, label_key)`**; idx `(tenant_id, status)` | 0.1.0 |
| `<p>dns_write_log` | `tenant_id`, `connection_id`, `action` (32), `provider_zone_id` NULL, `provider_record_id` NULL, `record_type` NULL, `idempotency_key` (64) NULL, `outcome` (`done` \| `failed`), `error_code` NULL, `actor_id` NULL, `occurred_at` | **unique `(tenant_id, idempotency_key)`** (when set); idx `(connection_id, occurred_at)` | 0.1.0 (Q-DNS-11) |
| `<p>dns_zone_snapshot` | `tenant_id`, `connection_id`, `provider_zone_id` (32), `name` (253, ASCII), `name_key` (253), `status` (16), `paused`, `zone_type` (16), `plan_name` (64) NULL, `name_servers` (json), `original_name_servers` (json), `original_registrar` (128) NULL, `account_id` (32), `account_name` (128) NULL, `ssl_mode` (16) NULL, `registrar_expires_on` (date) NULL, `gaps` (json), `record_count` (int), `provider_created_on`, `provider_modified_on` NULL, `activated_on` NULL, `local_written_at` NULL, `seen_generation` (bigint), `deleted_at` NULL (tombstone), `version` | **unique `(connection_id, provider_zone_id)`**; idx `(tenant_id, name_key)`, `(tenant_id, status)`, `(tenant_id, registrar_expires_on)`, `(deleted_at)` | 0.2.0 (0.1.0 writes upsert it when the table exists, §11) |
| `<p>dns_record_snapshot` | `tenant_id`, `connection_id`, `zone_snapshot_id`, `provider_record_id` (32), `record_type` (8), `name` (253), `name_key`, `content` (text), `ttl` (int), `proxied` NULL, `proxiable`, `priority` NULL, `data` (json) NULL, `comment` (100) NULL, `provider_modified_on` NULL, `local_written_at` NULL, `seen_generation`, `version` | **unique `(zone_snapshot_id, provider_record_id)`**; idx `(tenant_id, zone_snapshot_id, record_type, name_key)` | 0.2.0 |
| `<p>dns_refresh_state` | PK `connection_id`, `tenant_id`, `status`, `generation` (bigint), `lease_until` NULL, `lease_holder` (36) NULL, `last_attempt_at` NULL, `last_success_at` NULL, `last_error_code` (16) NULL, `last_error_at` NULL, `last_error_detail` (json: provider numeric codes, http status, phase; never a body) NULL, `requested_at` NULL, `zone_count`, `record_count`, `version` | idx `(tenant_id)`, `(status, lease_until)` | 0.2.0 |

`token_sealed` holds only the sealed envelope (§12.2); no table holds a plaintext token, a token hash usable for
lookup, or a provider response body. TXT `content` is stored in the snapshot in clear (it is public DNS data, and the
UI must show it); events and audit carry the fingerprint only (§13).

## 7. Ports

All in `Nowo\DnsKitBundle\Domain\Port`; each has a default; configured by service id.

### 7.1 Provider port

```php
interface DnsProviderInterface                                   // tagged nowo_dns_kit.provider
{
    public function key(): ProviderKey;
    public function capabilities(): ProviderCapabilities;

    /** Checks the token and derives scopes (F1). Never throws for an invalid token: status Invalid. */
    public function verifyToken(#[\SensitiveParameter] DnsApiToken $token): TokenCheck;

    /** @return list<ProviderAccount> */
    public function listAccounts(DnsApiToken $token): array;

    /** @param ?string $cursor opaque, from the previous Page */
    public function listZones(DnsApiToken $token, ?string $cursor = null, ?ZoneName $name = null): Page;

    /** Optional enrichment (F3): SSL mode, registrar expiry; gaps reported, never thrown for missing scope. */
    public function zoneDetails(DnsApiToken $token, Zone $zone): ZoneDetails;

    public function listRecords(DnsApiToken $token, ProviderZoneId $zone, ?string $cursor = null, ?RecordType $type = null): Page;

    public function createZone(DnsApiToken $token, ProviderAccountId $account, ZoneName $name): CreatedZone;
    public function deleteZone(DnsApiToken $token, ProviderZoneId $zone): void;

    public function createRecord(DnsApiToken $token, ProviderZoneId $zone, RecordInput $input): DnsRecord;
    public function updateRecord(DnsApiToken $token, ProviderZoneId $zone, ProviderRecordId $record, RecordPatch $patch): DnsRecord;
    public function deleteRecord(DnsApiToken $token, ProviderZoneId $zone, ProviderRecordId $record): void;

    /** Exact lookups used for idempotent retries (§11.2). */
    public function findZoneByName(DnsApiToken $token, ZoneName $name): ?Zone;
    /** @return list<DnsRecord> */
    public function findRecords(DnsApiToken $token, ProviderZoneId $zone, RecordType $type, RecordName $name): array;
}
```

All methods throw only `DnsKitException` subclasses (§5.4). A shipped `DnsProviderContractTestCase` (in `tests/` and
the dist kit) is the conformance suite for later providers.

### 7.2 Cloudflare adapter (`Infrastructure\Cloudflare`)

| Port method | Cloudflare v4 call (base `https://api.cloudflare.com/client/v4`; all to verify against the Cloudflare docs) |
|---|---|
| `verifyToken` | `GET /user/tokens/verify` (user tokens); on `1000`-style "invalid" for account tokens, `GET /accounts/{id}/tokens/verify` for each account seen in `GET /accounts`; scopes by probes: `GET /zones?per_page=5` (ZoneRead), `GET /zones/{first}/dns_records?per_page=5` (DnsRead), `GET /zones/{first}/settings/ssl` (ZoneSettingsRead), `GET /accounts/{id}/registrar/registrations?per_page=5` (RegistrarRead; 0.3.1, was `registrar/domains`); `ZoneEdit` / `DnsEdit` from the zone objects' `permissions` array when present (e.g. `#dns_records:edit`), else `Unknown` |
| `listAccounts` | `GET /accounts?page=&per_page=50` |
| `listZones` | `GET /zones?page=&per_page=50&name=` (`result_info.page`, `total_pages`; cursor = next page number, opaque) |
| `zoneDetails` | `GET /zones/{id}/settings/ssl` → `result.value`; `GET /accounts/{account}/registrar/registrations/{name}` → `expires_at` (0.3.1, was `registrar/domains/{name}`) |
| `listRecords` | `GET /zones/{id}/dns_records?page=&per_page=<capability>&type=` (records `per_page` max to verify; assume 5 000, fall back to 100) |
| `createZone` | `POST /zones` `{"name","account":{"id"},"type":"full"}` → `result.name_servers` |
| `deleteZone` | `DELETE /zones/{id}` |
| `createRecord` | `POST /zones/{id}/dns_records` `{type,name,content,ttl,proxied?,priority?,data?,comment?}` |
| `updateRecord` | `PATCH /zones/{id}/dns_records/{record}` with the patch fields only |
| `deleteRecord` | `DELETE /zones/{id}/dns_records/{record}` |
| `findZoneByName` | `GET /zones?name=<ascii>` + exact `===` on `name` |
| `findRecords` | `GET /zones/{id}/dns_records?type=&name=<fqdn>` (exact match parameter syntax to verify) + exact compare |

- **Envelope** `{success, errors:[{code,message}], messages, result, result_info{page,per_page,count,total_count,total_pages}}`
  (to verify). `success: false` ⇒ map by numeric `code` (table in `ErrorMapper`, every code marked "to verify" until
  checked); unmapped ⇒ `DnsProviderResponseException` with codes only. Provider `message` strings are **never** copied
  into exceptions, logs or events (they can echo input).
- Pagination is bounded: `max_pages` per listing (default 200), `next` / cursor fields from the body are ignored except
  the integers `page` / `total_pages`; a server cursor, when used, is validated `^[A-Za-z0-9._~-]{1,512}$`.
- Path segments come only from validated VOs (`ProviderZoneId` 32-hex etc.); query strings via `http_build_query`.

### 7.3 Host ports

```php
interface DnsAccessCheckerInterface
{
    /** Deny by default. $subject: connection id, provider zone id, provider record id (as far as it goes), for per-object rules. */
    public function isGranted(DnsPermission $permission, TenantRef $tenant, ?ActorRef $actor, ?DnsSubjectRef $subject = null): bool;
}
interface DnsTenantGateInterface
{
    /** Plan module / service approved for the tenant. Checked by every service call AND the actor-less refresh. */
    public function isEnabled(TenantRef $tenant): bool;
}
interface DnsTenantResolverInterface { public function current(): ?TenantRef; }       // UI and console default only
interface DnsActorResolverInterface  { public function current(): ?ActorRef; }        // default: security user identifier
interface DnsSecretBoxInterface
{
    public function seal(#[\SensitiveParameter] string $plaintext, SecretContext $context): SealedSecret;
    /** @throws DnsSecretUnsealException */
    public function unseal(SealedSecret $sealed, SecretContext $context): DnsApiToken;
    public function currentKeyId(): string;
}
interface DnsAuditSinkInterface { public function record(DnsAuditEntry $entry): void; }    // after commit; default PSR log line
interface DnsKitSettingsProviderInterface { public function settings(): DnsKitSettings; } // §15
```

| Port | Default | The host application mapping |
|---|---|---|
| `DnsAccessCheckerInterface` | `ConfigurableDnsAccessChecker`: role lists from `security.*_roles` (tenant-agnostic, single-tenant hosts) | `domains.view\|create\|edit\|delete\|connections` in the entered billing account's permission sets |
| `DnsTenantGateInterface` | `AlwaysEnabledDnsTenantGate` | `PlanFeatureGate::isIncluded(PlanModule::Domains, $account)`; `false` ⇒ refresh skipped, services throw `DnsAccessDeniedException(reason: plan)`; the host application renders "Not included in your plan" |
| `DnsTenantResolverInterface` | `SingleTenantResolver` (`default`) | Entered billing account |
| `DnsActorResolverInterface` | `getUserIdentifier()` of the security user, null in CLI unless `--actor` | The host application user id |
| `DnsSecretBoxInterface` | `SodiumDnsSecretBox` when `secrets.keys` is set; otherwise the container refuses to boot with a connection store enabled | `DoctrineEncryptDnsSecretBox` bridge (Q-DNS-2) |
| `DnsAuditSinkInterface` | `PsrLogDnsAuditSink` | AuditKit bridge (sealed) |

`SecretContext` = purpose `dns.token`, `TenantRef`, `ConnectionId`; `aad()` = `nowo-dns-kit|v1|dns.token|<tenant>|<connection>`
so a sealed token copied to another row or tenant does not open.

## 8. Application services (all take a `DnsCommandContext`)

`DnsCommandContext(TenantRef $tenant, ?ActorRef $actor, bool $system = false, ?string $idempotencyKey = null)`.
`system: true` is only built by the bundle's own refresh handler / commands (never from a request).

| Service | Methods | Permission |
|---|---|---|
| `DnsConnectionServiceInterface` | `check(ctx, DnsApiToken): TokenCheck` (no write); `add(ctx, label, token): ConnectionView`; `replaceToken(ctx, id, token, int $expectedVersion)`; `relabel(ctx, id, label, v)`; `remove(ctx, id, v)`; `recheck(ctx, id): ConnectionView`; `list(ctx): list<ConnectionView>` | `ManageConnections` (list: `View`) |
| `DnsZoneServiceInterface` | `listLive(ctx, connId, cursor)` (console / debug only), `create(ctx, connId, ZoneName, ?ProviderAccountId): CreatedZoneView`, `delete(ctx, connId, zoneId, ZoneDeletion, ?int $expectedVersion)` | `Create` / `Delete` |
| `DnsRecordServiceInterface` | `create(ctx, connId, zoneId, RecordInput)`, `update(ctx, connId, zoneId, recordId, RecordPatch, ?int $expectedVersion)`, `delete(ctx, connId, zoneId, recordId, ?int $expectedVersion)` | `Create` / `Edit` / `Delete` |
| `DnsSnapshotRefresherInterface` (0.2) | `request(ctx, connId)` (enqueue), `refreshNow(ctx, connId): RefreshReport` (console / handler), `refreshTenant(ctx)` | `View` for a person; system for the schedule |
| `DnsSnapshotReaderInterface` (0.2) | `zones(ctx, ZoneFilter, PageRequest)`, `zone(ctx, ZoneSnapshotId)`, `records(ctx, ZoneSnapshotId, RecordFilter, PageRequest)`, `connectionStates(ctx)` | `View` |

`ConnectionView` carries id, label, provider, `tokenLast4`, token status / expiry, scopes, accounts, refresh state,
version: **no token, no sealed blob, no key id**. There is no getter anywhere that returns the token (§12).

`DnsKitGuard` runs first in every method: tenant gate (unless `system` and the gate is re-checked per tenant in the
refresh loop) → access checker (deny by default; `system` skips the person check only) → connection loaded by
`(tenant_id, id)` with `===` re-check (else `DnsNotFoundException`) → zone / record ids must belong to that connection's
snapshot or, before 0.2.0, to a live `findZone…` of that connection.

## 9. Snapshot and refresh (0.2.0)

### 9.1 Triggers

Scheduled (`nowo:dns-kit:refresh --all`, Scheduler bridge; the host application: every 6 h, only tenants whose gate is on); after
each write (the write enqueues `RefreshDnsConnection(connId, reason: write)`, debounced: `requested_at` set, one
message per connection per `refresh.debounce_seconds`, default 20); *Refresh* button (`request()`, enqueue, answers 202
at once). Without Messenger the request is recorded and the next console / scheduled run picks it up; the web request
never runs a refresh inline (F5, Q-DNS-9).

### 9.2 Run (one connection)

1. **Lease** (tiny unit): `UPDATE dns_refresh_state SET status='running', lease_until=now+ttl, lease_holder=:run,
   generation=generation+1, last_attempt_at=now WHERE connection_id=:c AND tenant_id=:t AND (lease_until IS NULL OR
   lease_until < now)`. 0 rows ⇒ "already running" (skip, not an error). Insert-or-ignore the row first.
2. Gate re-check; unseal token.
3. **Fetch, no transaction, no lock:** all zones (paced), per zone the records and the enrichment; caps
   `limits.max_zones_per_connection` (default 1 000), `limits.max_records_per_zone` (default 10 000). The lease is
   extended every 50 calls (`UPDATE … WHERE lease_holder=:run`; 0 rows ⇒ stop, someone took over).
4. **Apply** in chunks (one zone and its records per unit, records in batches of 500): upsert by
   `(connection_id, provider_zone_id)` / `(zone_snapshot_id, provider_record_id)`, set `seen_generation = :gen`;
   **skip** any row whose `local_written_at > :fetch_started_at` (a write landed after the fetch began; the write's own
   follow-up refresh will settle it).
5. **Sweep** (per zone, then per connection): rows of this connection with `seen_generation < :gen` and
   `local_written_at` older than the fetch start are deleted (records) or tombstoned (`deleted_at`, zones); only when
   the fetch of that zone / the zone list completed (a partial fetch never sweeps).
6. **Finish** (unit, `WHERE lease_holder=:run`): `status='ok'`, `last_success_at`, counts, clear lease; error columns
   kept as history of the last failure but `status` tells the state.
7. **Failure** at any step: `status='failed'`, `last_error_code` (`DNS_00x`), `last_error_at`, `last_error_detail`
   (phase, HTTP status, provider numeric codes); **snapshot rows untouched** beyond the chunks already applied (each
   chunk is internally consistent; the sweep did not run). Token invalid ⇒ connection `status='invalid'`.
8. After each committed chunk nothing is dispatched; after the run: `DnsSnapshotRefreshed` or
   `DnsSnapshotRefreshFailed` (§13).

Retries: transient provider errors retry 2× with backoff (2 s, 8 s) in the console / Messenger path; 429 honours
`Retry-After` up to `outbound.max_backoff_seconds` (default 60), then the run fails with `DNS_006` and the scheduler
retries later. Pacing: `outbound.max_requests_per_second` per connection (default 3, below 1 200 / 5 min; to verify).

### 9.3 Retention (Q-DNS-10)

Latest snapshot only (no history). Zone tombstones kept `snapshot.tombstone_days` (default 30) then purged by
`nowo:dns-kit:snapshot:purge`. Plan downgrade: snapshot and connections kept, refresh stops (gate). Connection
removal deletes its snapshot in chunks (§10). `nowo:dns-kit:tenant:erase <tenant>` deletes everything of a tenant
(connections, snapshot, write log) in chunks, for account deletion.

## 10. Concurrency (REQ-RUNTIME-003)

| Write path | Provider call | Unit(s) | Control | Conflict answer |
|---|---|---|---|---|
| Add connection | verify **before** the unit | 1 | unique `(tenant_id, label_key)`; caps by `SELECT COUNT … FOR UPDATE` on the tenant's connection ids (fixed order) | Duplicate label ⇒ 422 `DNS_001`; lock ⇒ `CONFLICT_001` |
| Replace token / relabel | verify before | 1 | `version` (`UPDATE … WHERE id AND tenant_id AND version`) | 0 rows ⇒ `StaleDnsRecordException`-style `DNS_010`; lock ⇒ `CONFLICT_001` |
| Remove connection | none | 1 (mark `removing`, version) + chunks of 500 rows + 1 (delete row) | `removing` blocks new writes and refresh; resumable by `nowo:dns-kit:connection:purge` | `CONFLICT_002` if a chunk committed before a conflict |
| Recheck token | verify before | 1 | `version`; result applied only if newer `checked_at` | — |
| Create / delete zone, create / update / delete record | **first, outside any unit** | 1 short unit: upsert / tombstone the snapshot row, `local_written_at = now`, write-log row | Snapshot row `version` checked **before** the provider call when `expectedVersion` is given (stale form ⇒ `DNS_010`, no provider call) | Unit lock conflict after the provider succeeded ⇒ replay ×3; final failure ⇒ `CONFLICT_002` (provider already changed; the refresh reconciles) |
| Refresh lease / extend / finish | — | tiny units | conditional UPDATE on `lease_until` / `lease_holder` | Held ⇒ skip |
| Refresh apply / sweep | fetched before | 1 per zone / 500 records | upsert on unique keys; generation + `local_written_at` rule (§9.2) | Replay ×3; final ⇒ run `failed` |
| Purges / erase | — | chunks of 500 | keyset by id | Replay; exit 1 |

- **Per-connection lock** = the refresh lease row. Writes do **not** take it (they would wait behind a 60 s fetch);
  the `local_written_at` rule makes a refresh unable to revert a newer write, and the write's follow-up refresh
  settles the rest. Two concurrent writes to the same record are serialised only by Cloudflare (last writer wins,
  F7); the snapshot `version` stops stale forms.
- No HTTP, mail or file I/O inside any unit (rule 9); locks taken in a fixed order (connection, zone, record by id).
- Replays hold no state from an earlier attempt: rows re-read, actor re-resolved, after-commit buffer per attempt.
- Real-database CI job "Databases" (MySQL 8.4, MariaDB 11.4, PostgreSQL 17; DBAL 3 and 4), required on `main`.
  Race tests: two adds with the same label; refresh apply vs record update (no revert); two refresh leases; remove
  connection vs refresh; committed-then-conflict (`CONFLICT_002`). `docs/CONCURRENCY.md` carries this table.

## 11. Write algorithms

### 11.1 Common

1. Guard (§8). 2. Load connection (status `active`; `invalid` ⇒ `DNS_004`; `removing` ⇒ `DNS_002`). 3. Validate input
against `capabilities()` (proxied only when `proxying` and the type is proxiable; TTL ≥ `minTtl`). 4. Optional
stale-form check on the snapshot `version`. 5. Unseal token (lives only for this call). 6. Provider call (no unit).
7. Unit: snapshot upsert / tombstone + `dns_write_log` row. 8. After the unit (committed or finally failed): event +
audit sink, then `request()` refresh. 9. Return a view (never the token).

### 11.2 Idempotency (REQ-RUNTIME-003 rule 7)

- `idempotencyKey` in the context (the host application: one per dialog submit) ⇒ `dns_write_log` unique `(tenant_id, key)`: a
  repeat with the same key returns the stored outcome without calling the provider.
- Without a key, retries are made safe by mapping: create record ⇒ "identical record exists" (`81058`, to verify) ⇒
  `findRecords` exact match ⇒ return it as created (`alreadyExisted: true`); create zone ⇒ "already exists" (`1061`,
  to verify) ⇒ `findZoneByName` in the same account ⇒ return it; otherwise `DNS_007`. Delete of an already-deleted id
  (404) ⇒ success with `alreadyGone: true` (snapshot tombstoned).

### 11.3 Proxied (Q-DNS-4)

The port and services require an explicit `proxied` for A / AAAA / CNAME when the provider supports proxying; there
is no hidden default. The UI preselects the configured `ui.proxied_default` (recommended `false`).

### 11.4 Zone delete (Q-DNS-3)

`delete()` requires `ZoneDeletion(typedName)`; the bundle compares `typedName` (normalised through `ZoneName`) with the
**provider's** current zone name (`===`) before calling `DELETE`; mismatch ⇒ `DNS_011`, no call. The zone's snapshot is
tombstoned (records kept with it) for `snapshot.tombstone_days`, so the UI can show "deleted on … by …" and a later
version can offer "re-create from snapshot". Optional `zone_delete.require_no_records: false` (when true, a zone with
records other than NS / SOA cannot be deleted).

## 12. Token handling and redaction

### 12.1 Input

- Only API tokens via `Authorization: Bearer`; never `X-Auth-Key` / `X-Auth-Email` headers in code (architecture test).
- `DnsApiToken` refuses the global-key shape (F8) and whitespace; the form field is `PasswordType`
  (`always_empty: true`, `autocomplete="off"`), never pre-filled, never echoed on a validation error.
- A token is checked (`verifyToken`) before it is stored; status ≠ `Active` ⇒ refused (`DNS_004`).

### 12.2 At rest

- Sealed with `DnsSecretBoxInterface` (AEAD, context-bound AAD, §7.3). Sodium default:
  `sodium_crypto_aead_xchacha20poly1305_ietf_encrypt`, random 24-byte nonce, envelope
  `v1.<key_id>.<base64url(nonce‖ciphertext)>`, buffers wiped with `sodium_memzero`. Keys from `secrets.keys` (map
  key id ⇒ 32-byte base64 key, **env-only**, REQ-RUNTIME-004 rule 6) with `secrets.current_key_id`; old keys kept for
  rotation; `nowo:dns-kit:secrets:rotate` re-seals in chunks under `version`.
- DoctrineEncrypt bridge: binds the same context string the way InstanceSettings' `enc:v2` sealer does (to check
  against DoctrineEncrypt 2.15 API at build time).
- Only `token_last4` is readable; no unsealed copy is cached (no memo, no cache pool, no session).

### 12.3 Never in output

| Channel | Rule | Test |
|---|---|---|
| Getters / views / DTOs / events / audit | No method returns the token or the sealed blob; `ConnectionView` has `tokenLast4` only | Reflection test over every public class: no property / method returns `DnsApiToken`, `SealedSecret` or a string from the token column |
| Exceptions | Static messages; no provider `message`; `#[\SensitiveParameter]` on every parameter that carries a token | Canary in every exception path; stack traces with `zend.exception_ignore_args=0` |
| Logs | Logger context built from VOs that redact; HttpClient logger off for the bundle's scoped client; HttpLog bridge names calls `dns_kit.cloudflare` and lists `Authorization` as redacted (to verify HttpLog's default) | Canary scan of the test log handler |
| Var dumps / profiler | `__debugInfo` redacted; the scoped client is excluded from the profiler's HTTP panel body capture where possible (to verify) | `var_dump` / `print_r` / `var_export` / `serialize` / `json_encode` canary test |
| DB | Only `token_sealed`; no plaintext in any other column | Canary scan of every table after the suite |
| HTML (UI) | Token field always empty; no data attribute | Rendered-page canary scan (functional + e2e) |

The **canary test**: a fixed fake token (`dnskitcanary_` + 40 fixed characters, not a real token) flows through add,
check, replace, every write, refresh success and failure (401, 403, 429, 500, timeout, malformed body); afterwards the
suite asserts the canary string (and its base64 / URL-encoded / JSON-escaped forms) appears nowhere in logs, events,
audit entries, exceptions (message + trace args), DB rows other than the sealed column, rendered HTML, Messenger
envelopes and profiler data.

## 13. Events and audit

`Domain\Event`, `final readonly`, dispatched **after** the bundle's unit ends (REQ-ARCH-001 rules 4 and 7) through a
per-call after-commit buffer; a rolled-back or replayed attempt drops what it collected. Constants in
`Infrastructure\Symfony\Event\DnsKitEvents`.

Common fields (`DnsEvent`): `TenantRef $tenant`, `?ActorRef $actor`, `ConnectionId $connection`, `DnsAction $action`,
`\DateTimeImmutable $occurredAt`.

| Event | Extra fields |
|---|---|
| `DnsConnectionAdded`, `DnsConnectionTokenReplaced`, `DnsConnectionRelabelled`, `DnsConnectionRemoved` | `ProviderKey`; `TokenReplaced`: `previousLast4`, `newLast4` |
| `DnsConnectionChecked` | `TokenStatus`, scope map (states only) |
| `DnsZoneCreated` | `ProviderZoneId`, `ZoneName`, assigned name servers, `alreadyExisted` |
| `DnsZoneDeleted` | `ProviderZoneId`, `ZoneName`, `recordCountAtDeletion`, `alreadyGone` |
| `DnsRecordCreated`, `DnsRecordUpdated`, `DnsRecordDeleted` | `ProviderZoneId`, `ProviderRecordId`, `RecordType`, `RecordName`, `DnsRecordValues $values` (and `$previous` on update / delete), `list<string> $changedFields` (update) |
| `DnsSnapshotRefreshed` (0.2) | zone / record counts, added / changed / removed counts, duration ms |
| `DnsSnapshotRefreshFailed` (0.2) | error code, phase, `transient` |

`DnsRecordValues`: `ttl`, `proxied`, `priority`, and `content` **or** `contentFingerprint`: TXT content is always
replaced by `sha256:<hex>`; other types carry the content in clear (IP addresses and host names are public DNS data
and the audit needs them; Q-DNS-6). `snapshotSynced: bool` on write events says whether step 7 committed. Events never
carry the token, `last4` excepted on connection events.

Audit (`DnsAuditSinkInterface`, after the unit): keys `dns.connection.{added,token_replaced,relabelled,removed,checked}`,
`dns.zone.{created,deleted}`, `dns.record.{created,updated,deleted}`, `dns.snapshot.refresh_failed`; same fields as the
events; AuditKit bridge seals them. A failure to audit after a provider write is logged as an error and rethrown only
in `audit.fail_mode: strict` (default `log`, since the provider change already happened; the host application may choose strict).

Access-check events for the UI (house pattern): `DnsKitEvents::CONNECTION_ACCESS_CHECK`, `ZONE_ACCESS_CHECK`,
`RECORD_ACCESS_CHECK` (`grant()` / `deny()` / default = the checker's answer).

## 14. Outbound policy (REQ-RUNTIME-001, SSRF)

1. **One host.** Base URL is a class constant `https://api.cloudflare.com/client/v4/`; no config key, no DB value, no
   request value can change it (so REQ-RUNTIME-004 rule 8 is met by construction). Tests may swap only the
   `HttpClientInterface` (MockHttpClient).
2. **Guard.** `RuntimeOutboundUrlGuard::httpClientOptions($url)` on every call (public IP pinned, private / loopback /
   link-local / metadata refused; `allowPrivate` never set). Refusal ⇒ `DNS_008` (`guard_refused`).
3. **Options.** `max_redirects: 0` (3xx ⇒ `DNS_008`), `timeout` (idle, default 10 s), `max_duration` (default 20 s,
   per call), TLS verification on (no config to disable it), `User-Agent: nowo-dns-kit/<version>`,
   `Accept: application/json`.
4. **Caps.** Streamed body capped at `outbound.max_response_bytes` (default 8 MiB, decoded bytes); `json_decode` with
   `JSON_THROW_ON_ERROR`, depth 16; envelope shape checked key by key; strings bounded per field.
5. **Retries / backoff.** Console / Messenger: transient ×2 (2 s, 8 s), 429 honours `Retry-After` (≤ 60 s). **Web
   request: no sleep, no retry**; 429 ⇒ `DnsRateLimitedException(retryAfter)` so the host answers 429 + `Retry-After`.
6. **Pacing.** Per-connection token bucket in memory for one run (refresh), plus the provider's 429 as the authority;
   no cross-worker shared bucket in 0.x (risk R3).
7. **Kill switch.** `outbound.enabled: false` (env-only) ⇒ every provider call throws `DNS_008` (`outbound_disabled`)
   before DNS resolution; pages keep working from the snapshot.
8. **Worker mode.** No response, stream or client state kept; the token lives in a local variable for one call.

## 15. Configuration and SETTINGS (REQ-SF-006, REQ-RUNTIME-004)

```yaml
nowo_dns_kit:
    doctrine: { entity_manager: null, table_prefix: nowo_, mapping: xml }      # bootstrap, env-only
    providers:
        cloudflare: { enabled: true }                                          # bootstrap, env-only
    secrets:
        box: null               # service id of DnsSecretBoxInterface; null = sodium with keys below
        keys: {}                # '%env(json:NOWO_DNS_KIT_KEYS)%'  key id ⇒ base64 32 bytes   (env-only, secret)
        current_key_id: null    # (env-only)
    outbound:
        enabled: true           # env-only kill switch (security control)
        timeout: 10             # 1..60 s
        max_duration: 20        # 1..120 s
        max_response_bytes: 8388608
        max_requests_per_second: 3     # 1..20
        retries: 2              # 0..5, console / Messenger only
        max_backoff_seconds: 60 # 0..300
    limits:
        max_connections_per_tenant: 10   # 1..100
        max_zones_per_connection: 1000   # 1..10000
        max_records_per_zone: 10000      # 1..100000
    snapshot:                   # 0.2.0
        enabled: false          # bootstrap (tables, handler), env-only
        tombstone_days: 30      # 0..365
        stale_after_hours: 24   # UI "stale" badge
    refresh:
        debounce_seconds: 20    # 0..600
        lease_seconds: 300      # 60..3600
        scheduler: { enabled: false, cron: '17 */6 * * *' }   # bootstrap
    zone_delete: { require_no_records: false }
    audit: { fail_mode: log }   # log | strict
    ui:                         # 0.2.0, optional
        enabled: false          # bootstrap
        path_prefix: /dns
        proxied_default: false
    security:                   # REQ-UI-002 canonical keys
        access_roles: [ROLE_ADMIN]
        access_checker: null
        allow_unauthenticated: false
        dashboard_roles: []     # View
        manage_roles: []        # Create / Edit / Delete
        settings_roles: []      # ManageConnections
    gate: null                  # service id of DnsTenantGateInterface
    tenant_resolver: null
    actor_resolver: null
    settings_provider: null     # service id of DnsKitSettingsProviderInterface
```

`DnsKitSettingsProviderInterface::settings(): DnsKitSettings` (typed VO, rule 1) serves the **runtime** settings; the
default reads the config tree / env (rule 2); a runtime-setting-contract bridge reads InstanceSettings / RuntimeEnv
when the host opts in (rule 4 alias). Values are read per run, clamped and validated in the bundle (rule 9); invalid
⇒ default for limits, **fail closed** for `outbound.enabled`. `DnsKitSettings::definitions()` exposes the table below
in code (rule 5); `docs/CONFIGURATION.md` repeats it.

| Setting | Type | Default | Secret | Source |
|---|---|---|---|---|
| `outbound.enabled` | bool | true | no | **env-only** (security control) |
| `outbound.timeout`, `max_duration`, `max_response_bytes`, `max_requests_per_second`, `retries`, `max_backoff_seconds` | int | above | no | env or DB |
| `limits.*` | int | above | no | env or DB |
| `snapshot.tombstone_days`, `stale_after_hours`, `refresh.debounce_seconds`, `refresh.lease_seconds` | int | above | no | env or DB |
| `zone_delete.require_no_records`, `audit.fail_mode` | bool / enum | false / log | no | env or DB (`fail_mode` invalid ⇒ `strict`) |
| `ui.proxied_default` | bool | false | no | env or DB |
| `secrets.keys`, `secrets.current_key_id` | map / string | — | **yes** | **env-only** (root encryption key) |
| `doctrine.*`, `providers.*.enabled`, `snapshot.enabled`, `ui.enabled`, `refresh.scheduler.*`, `security.*`, service ids | various | above | no | **env-only** (bootstrap / compile-time) |

Tenant tokens are **not** settings (F9): no env variable, no settings row, no fallback.

## 16. Access and UI (REQ-UI-002; 0.2.0, optional)

- Bundle UI only when `ui.enabled` and the host imports `@NowoDnsKitBundle/config/routes.php`; routes
  `nowo_dns_kit_*` under `ui.path_prefix`; `DnsKitGuard` first in every action: no user ⇒ login / 401; gate off ⇒ 403
  page "not included"; permission denied ⇒ 403; foreign id ⇒ 404. CSRF on every POST (REQ-SEC-005), FormKit forms,
  `#[AsWriteUnit]` only on actions without provider calls (connection relabel / remove).
- 0.2.0 scope (Q-DNS-12): connections (add with *Test connection*, replace, relabel, remove; scopes shown as
  present / missing / unknown), zone list (search, filters by connection / status / expiring in 30 days, flags:
  not active, SSL off / flexible, expiry ≤ 30 days), zone detail (records, search, type filter, link to the Cloudflare
  dashboard), refresh state with last error and time, *Refresh* (enqueue). Write dialogs (add zone / record, edit,
  delete with typed name) in 0.3.0 unless the owner chooses otherwise.
- UiKit pages (`ListPage`, `ShowPage`, `FormPage`), dialogs loaded on demand, 7 locales, phone-first, axe clean,
  e2e per profile.
- The host application builds its own pages on the services (§8) and the reader; it does not need the bundle UI.

## 17. Standard vs DDD host (REQ-ARCH-001)

| Topic | Standard host | DDD / hexagonal host |
|---|---|---|
| Tenancy | `SingleTenantResolver` (`default`), role-based checker | Host resolver, checker and gate (the host application) |
| Storage | Default connection, attribute or XML mapping, read-only entities | Own connection by config, XML mapping, reads through `DnsSnapshotReaderInterface` |
| Flush | Never (DBAL write units) | Same |
| Secrets | Sodium box with env keys | DoctrineEncrypt bridge or own box |
| Events | Symfony dispatcher after commit | Same; host maps to its bus |

`docs/USAGE.md` has both sections plus a "DDD / hexagonal host" section listing ports to implement; both kinds run
the functional suite (standard fixture: default EM + attributes + sodium; DDD fixture: second connection, XML,
custom checker / gate / resolver / box).

## 18. Worker mode (REQ-RUNTIME-002)

Services hold configuration only; no tenant, actor, token or snapshot in properties or statics; settings read per run
(or a versioned cache); after-commit buffer per call; refresh pacing state per run object; lease released in
`finally`. Tests: 500 alternating-tenant service calls in one kernel (no cross-tenant leak, flat memory); Igor +
`phpstan-frankenphp` green.

## 19. Test plan (100 % PHP coverage, PHPStan max, no live network)

- **Fixtures:** recorded / hand-written Cloudflare envelopes (verify active / expired / invalid, accounts, zones pages
  1–2, records with every type, SSL, registrar, errors 400 / 401 / 403 / 404 / 409-like codes / 429 with `Retry-After` /
  500 / malformed / oversized / 3xx), served through `MockHttpClient`; a test fails if a real client is built. Every
  fixture marked with its "to verify" status until checked against the docs.
- **Unit:** every VO (regexes `/D`, trailing newline, ZWSP, IDN, look-alikes, global-key refusal), record content per
  type, capabilities validation, error mapper table, pagination bounds, secret box (seal, unseal, wrong key, tampered,
  other tenant / connection AAD, rotation), redaction of `DnsApiToken` in all dump paths.
- **Contract:** `DnsProviderContractTestCase` run against the Cloudflare adapter.
- **Services:** permission matrix (each `DnsPermission` × allowed / denied × gate on / off × system), stale versions,
  idempotency key replay, "already exists" mapping, zone delete typed-name mismatch, provider failure after
  validation, unit failure after provider success (`snapshotSynced: false`, event still sent, `CONFLICT_002`).
- **Tenant isolation:** two tenants with look-alike ids (`ORG-1` / `org-1`, trailing space, NO PAD) and the same
  Cloudflare zone; every service and reader method called with the other tenant's connection / zone / record ids
  ⇒ `DNS_002`; snapshot queries never return the other tenant's rows; sealed token moved to the other tenant's row
  does not open.
- **SSRF:** guard refusal (private, loopback, metadata IPs via a resolver stub), 3xx refused, base URL not
  configurable (container test), ids with `../`, `%2F`, `?`, `#` refused before any call, `next`-style URLs in bodies
  ignored.
- **Canary:** §12.3.
- **Refresh (0.2):** success, partial fetch (no sweep), failure keeps the snapshot with error code and time, 429
  backoff in console and immediate failure in web, lease contention, write-during-refresh not reverted, tombstones and
  purge, caps, 100 zones / 5 000 records timing with a mock (SC-002 budget in calls, not seconds).
- **Concurrency (real DBs, §10)** and **worker** (§18). **Both host kinds** (§17). **UI (0.2):** functional per
  profile + Playwright e2e (guest, no permission, each single permission, all, gate off), CSRF, 404 on foreign ids,
  axe.

## 20. Version plan

| Slice | Version | Content | Audit |
|---|---|---|---|
| S0 scaffold | `main`, no tag | Composer, Docker (MySQL 8.4, MariaDB 11.4, PostgreSQL 17), Makefile + release-check, CI matrix, PHPStan max + frankenphp rules, Igor, Rector, CS (PER), Deptrac, 100 % gate, Spec Kit baseline, docs skeleton, Flex recipe, strict config tree, REQ-GIT-001 (no AI trailers), REQ-GIT-002 protection after the first push | — |
| **S1 block A** | **0.1.0** | Domain (§5), port + Cloudflare adapter (§7) incl. writes, connections + sealed tokens + sodium box + DoctrineEncrypt bridge, services with guard (§8), host ports, events + audit sink + AuditKit bridge, write log + idempotency, settings port (§15), console (`connection:{add,check,list,remove,purge}`, `zones:list`, `secrets:rotate`, `schema-check`), canary / isolation / SSRF / concurrency / worker tests, demo (console + minimal UiKit page listing connections) | **Immediate** (secrets, SSRF, tenant isolation) |
| **S2 block B** | **0.2.0** | Snapshot tables, refresher + Messenger handler + Scheduler bridge, reader, tombstones + purge, tenant erase, optional UiKit UI (§16, read-only + connections), e2e | **Immediate** (permissions UI) |
| S3 | 0.3.0 | UI write dialogs (add zone / record, edit, delete with typed name) if not in 0.2 (Q-DNS-12) | Batched |
| Later | 0.x | Second provider (Q-DNS-5), zone export before delete, record batch endpoint, MailKit / Uptime helpers (the host application follow-up) | — |
| 1.0.0 | after the host application adoption | `bundle-req-audit` 100 %, SEC-004 | Immediate |

The host application dependency: the host application T001 needs 0.1.0; the host application block A's snapshot list (T004 / T005) needs **0.2.0** under this
split (Q-DNS-13).

## 21. Docs set

README (REQ-DOCS-019 order), `docs/{INSTALLATION,CONFIGURATION,USAGE (standard + DDD sections),CONCURRENCY,SECURITY,
PRIVACY,ARCHITECTURE,UPGRADING,CHANGELOG,ROADMAP,CONTRACT}.md`, `docs/CLOUDFLARE.md` (token permissions to create,
which scope enables what, account-owned vs user tokens), `.github/SECURITY.md`. All English.

## 22. Risks

| # | Risk | Mitigation |
|---|---|---|
| R1 | Cloudflare API details in this contract are from memory (verify response, error codes, per_page limits, rate limit, CAA / SRV shapes, zone `permissions` field) | Every such item marked; S1 starts with a verification pass against the docs and records fixtures; the error mapper defaults to "permanent, codes only" |
| R2 | Write scopes cannot be proven without writing (F1) | `Unknown` state; write buttons enabled with a warning when Unknown, disabled only when Missing (Q-DNS-7); first 403 on write flips the scope to Missing |
| R3 | Rate limit is per user / token across all workers; parallel refreshes of the same Cloudflare user from several tenants share it | Pacing per connection + 429 authority; scheduler staggers tenants; SC-002 met only with large record pages (to verify) |
| R4 | Provider change succeeds, snapshot unit fails | Event + audit still sent (`snapshotSynced: false`), `CONFLICT_002`, refresh reconciles |
| R5 | Concurrent edits at Cloudflare (dashboard + the host application) | Last writer wins at the provider; snapshot `version` stops stale forms; refresh shows the truth |
| R6 | Token leak through a third-party logger (HttpClient debug, HttpLog, profiler, Sentry) | Scoped client with logging off, `#[\SensitiveParameter]`, canary test including profiler and Messenger envelopes; docs list host-side redaction for Sentry |
| R7 | Two tenants connect the same Cloudflare account | Allowed; snapshots are per tenant; isolation tests cover it (Q-DNS-14) |
| R8 | Zone delete is irreversible at Cloudflare | Typed name enforced in the service, `domains.delete` only, tombstone with records for 30 days, optional `require_no_records` |
| R9 | Sodium root key loss = every token unusable | Documented rotation and backup; DoctrineEncrypt for the host application (managed key); connections flip to "needs a new token" instead of crashing |
| R10 | DNS content (TXT) may hold verification secrets | TXT hashed in events and audit; snapshot visible only with `View`; not exported in 0.x |

## 23. The host application conflicts and notes (relay to the host application)

1. FR-005 *Refresh* under `#[AsWriteUnit]` and synchronous "after each write" refresh: breaks REQ-RUNTIME-003 rule 9 and
   REQ-RUNTIME-001 (60 s in a web request). Proposed: enqueue (202) + Messenger handler (§9.1).
2. FR-004 assumes `/user/tokens/verify` lists scopes; it does not (to verify). Proposed: probes + `Unknown` (F1).
3. Scenario 2 / FR-007 (SSL mode, registrar expiry) need scopes beyond Zone:Read + DNS:Read (to verify); proposed as
   optional scopes with "unknown" display (F3).
4. FR-008 create zone needs a Cloudflare account id; the dialog needs an account picker when a token sees several
   accounts (F2).
5. The host application block A needs the snapshot, which the requested split puts in bundle 0.2.0 (§20).
6. "Id-only events" vs "TXT values hashed in payloads" and FR-011 audit content: events carry ids + values with TXT
   hashed (Q-DNS-6).
7. FR-002 tenant mismatch = 404 is kept; permission denials stay 403 (REQ-UI-002) — compatible. 0.2.1: a per-object
   deny on an object the person may not view answers 404 like a missing one (deviation E15).

## 24. 0.1.0 build deviations

What slice S1 (0.1.0) does differently from the text above, and why. Everything else is built as written.

| # | Section | Contract | 0.1.0 | Reason |
|---|---|---|---|---|
| D1 | 7.1 | Port methods as listed | Adds `findZone(token, zoneId)` and `findRecord(token, zoneId, recordId)` | Before the 0.2.0 snapshot the services check a zone / record id against the provider (section 8), compare the typed name with the provider's current zone name (11.4) and need the previous values of a record for the events (13) |
| D2 | 8 | Zone service `listLive`, `create`, `delete`; record service writes | Adds `DnsZoneServiceInterface::details()` and `DnsRecordServiceInterface::listLive()` | Live reads for console / debug / 0.1.0 hosts until the 0.2.0 reader exists |
| D3 | 8, 10 | `expectedVersion` on zone and record writes checks the snapshot row | A non-null `expectedVersion` is refused with `DNS_001` (`expected_version_unsupported`) | No snapshot row exists before 0.2.0; refusing is safer than ignoring a stale-form check the caller asked for |
| D4 | 6.2, 11.2 | `dns_write_log.outcome` `done \| failed` | Adds `pending` (the reservation of an idempotency key before the provider call), `request_hash` (SHA-256 of the canonical request) and `flag` (`already_existed` / `already_gone`); a key reused for another request is `DNS_001` (`idempotency_key_reused`), a key whose call is still running is the new `DNS_015` (409); a pending row older than 300 s is taken over by one conditional update | Without a reservation two concurrent submits with the same key would both call the provider (REQ-RUNTIME-003 rule 7) |
| D5 | 6.2, 10 | Cap by `SELECT COUNT … FOR UPDATE` | Column `slot` with unique `(tenant_id, slot)`; an add takes the first free slot, a concurrent taker makes it try the next | A count under `FOR UPDATE` does not see the other transaction's uncommitted insert on PostgreSQL; the unique slot holds the cap on every platform |
| D6 | 5.4 | `DNS_013` for every unseal failure | Adds `DnsSecretKeyUnavailableException` (`DNS_014`, transient) for a key id that is not configured or a box that cannot load its key; the connection is then **not** marked invalid | CrmKit audit ZAM-D2: a dropped key must never be taken for a bad value |
| D7 | 10 | Remove = mark `removing` + chunked snapshot delete + delete row; `connection:purge` | One versioned unit deletes the row (the write log is kept: ids only); `connection:purge` arrives with the snapshot in 0.2.0 | There is no snapshot to delete in 0.1.0 |
| D8 | 10, 14 rule 9 | No HTTP inside a unit | Also **enforced**: a provider call, a relabel or a remove while a transaction is open on the kit's connection throws a `LogicException` (relabel / remove: audit ZFN-L4, their events must follow the commit) | A host wrapping the call in `#[AsWriteUnit]` or its own transaction would otherwise break rule 9 silently |
| D9 | 13 | `recordCountAtDeletion`, `snapshotSynced` (snapshot unit) | `recordCountAtDeletion` is null; `snapshotSynced` tells whether the write-log unit committed | No snapshot in 0.1.0 |
| D10 | 13 | Access-check events `CONNECTION_ACCESS_CHECK`, `ZONE_ACCESS_CHECK`, `RECORD_ACCESS_CHECK` | Not in 0.1.0 | They belong to the UI pages of 0.2.0 |
| D11 | 14 | `RuntimeOutboundUrlGuard::httpClientOptions($url)` | `OutboundUrlGuard::httpClientOptions($url, allowPrivate: false, resolveDns: true)` on the kit's own guard instance, with its own `nowo_dns_kit.dns_lookup` | The runtime guard follows the host's `allowPrivate` resolver; the contract says "`allowPrivate` never set", so the kit forces it off whatever the host configured |
| D12 | 14 rule 6, 15 | Pacing `outbound.max_requests_per_second`; `snapshot.*`, `refresh.*`, `ui.*` keys | Not in 0.1.0 (the strict tree only has the keys 0.1.0 uses) | Pacing serves the refresh run; the other keys configure 0.2.0 features; dead configuration is refused |
| D13 | 7.2 | Records `per_page` 5 000 with a 100 fallback | 100 (`CloudflareDnsProvider::RECORDS_PER_PAGE`) | The maximum is "to verify"; 100 is safe, and large pages matter for the 0.2.0 refresh |
| D14 | 15 | runtime-setting-contract bridge | Instance Settings bridge (`instance_settings.enabled: true`, section `dns_kit`) behind the same `DnsKitSettingsProviderInterface`; `settings_provider` stays the alias key | The house wave-1 pattern (ManualKit, Pwa, TranslationYamlTools); a host can still alias the port to a runtime-setting-contract provider |
| D15 | 2, 16 | Translation locales en, es, ca, eu, gl, fr, pt | en, es, it, fr, pt, de, nl, ca, eu, gl | REQ-I18N-002 requires the seven house locales (it, de, nl included) |
| D16 | 3, 4 | Bridges AuditKit, DoctrineEncrypt, RuntimeSetting, Scheduler, HttpLog, Messenger | AuditKit, DoctrineEncrypt and Instance Settings; Scheduler, Messenger and HttpLog arrive with the refresh in 0.2.0 | The kit's HTTP client has no logger and is not traced, so an HttpLog naming bridge has nothing to name in 0.1.0 |
| D17 | 6.1 | Microseconds on `updated_at` | Seconds | Microseconds order snapshot writes against a refresh (0.2.0); nothing compares them in 0.1.0 |
| D18 | 7.2 | `verifyToken` checks every account for an account-owned token | The first five accounts | Bounds the calls of a check (a token sees at most a few accounts in practice) |
| D19 | 5.3 | TXT "quoted by the adapter as the API expects" | Sent as is; a fully quoted single string read back is unquoted | Cloudflare's quoting rule is "to verify"; sending the plain value is what its dashboard does |
| D20 | 7.3 | Default checker: role lists per permission | Also requires the context's actor to be the signed-in user | A person context built for another actor must not borrow the current user's roles |
| D21 | 12.1 | Token from a form field | Console: hidden prompt or the first line of STDIN, never an argument; `connection:remove` needs `--expected-version` | Process lists and shell history; no blind removal |
| D22 | 20 S1 | "minimal UiKit page listing connections" | The demo page (UiKit layout) lists connections and their live zones through the services; the bundle ships no page | The bundle UI is 0.2.0 (Q-DNS-12) |
| D23 | 11.2 | Stale reservation after 300 s | Window from the settings (`DnsWriteExecutor::staleSeconds()`, at least 300 s); a write whose reservation was taken over answers `CONFLICT_002` and publishes nothing | Audit ZFN-L1: a long console write could be overtaken while still running |
| D24 | 10 | Recheck "no version bump" | Recheck, mark-invalid and scope-missing updates bump `version` | Audit ZFN-L2: a relabel or re-seal read earlier must not write the old status back |
| D25 | 11.4, 15 | `require_no_records` counts "records other than NS / SOA"; invalid = default | Counts every row the provider lists (its total, types the kit does not manage included); an invalid value is on | Audit ZFN-L3: a deletion guard fails closed (REQ-RUNTIME-004 rule 9) |
| D26 | 14 rule 5 | Console / Messenger only by SAPI | `outbound.backoff: auto | always | never` (bootstrap) | Audit ZFN-I2: hosts serving HTTP from the `cli` SAPI |

Items left for 0.2.0 (contract sections 9, 16, 20 S2): the snapshot tables and reader, the leased refresh with its
Messenger handler and Scheduler bridge, tombstones and their purge, `connection:purge`, `tenant:erase`, pacing, the
read-only UiKit UI with its access-check events, and the HttpLog naming bridge. Later (the host application, 2026-12-02): an
optional BIND export before a zone delete (Q-DNS-3 b).

## 25. 0.2.0 build deviations

What slice S2 (0.2.0: sections 9, 10, 13, 15 and 16) does differently from the text above, and why. Items D10, D12,
D16, D17 and the 0.2.0 parts of D3, D7 and D9 of section 24 are closed by this slice.

| # | Section | Contract | 0.2.0 | Reason |
|---|---|---|---|---|
| E1 | 6.1, 15 | Snapshot tables part of the mapping | Mapped (second mapping `NowoDnsKitBundleSnapshot`) and served only with `snapshot.enabled: true` | A minor release adds no table to hosts that do not use the snapshot |
| E2 | 6.2 | `data` JSON on record rows; `registrar_expires_on` a date; provider ids 32 | No `data` column (the canonical content text carries CAA / SRV parts); expiry `datetime_immutable`; provider ids 64 like the write log; comments cut to 100 characters | One content form to compare and show; the kit's instant helpers; the same id rules everywhere |
| E3 | 6.1, 9.2 | Microseconds; skip rows with `local_written_at > fetch_started_at` | Seconds; skip at `>=` (same second counts as after) | DBAL instants are stored to the second on every platform; the comparison errs on keeping the write |
| E4 | 9.2 steps 3-4 | Fetch everything, then apply | Zone list first, then zone by zone: fetch its enrichments and records (no transaction), apply them, sweep them | Bounded memory (one zone's records at a time); every apply still follows a complete fetch of what it applies, and a failed fetch never sweeps |
| E5 | 9.2 step 4 | Skip rows written after the fetch start | A zone written locally after the fetch start is skipped as a whole (zone row, records and their sweep); record writes mark their zone | A deleted record leaves no row to stamp: only the zone mark keeps a run from re-inserting it |
| E6 | 9.1 | Debounce by `requested_at` | The lease clears `requested_at`; a request during a run sends no message and the run sends one follow-up at its end | One message per connection and no request lost to a running fetch |
| E7 | 9.2 | Refresh retries transient errors 2× | The client's retries (console / Messenger only, `outbound.retries`) are the only ones | One retry policy per call; a failed run is retried by the next request or schedule |
| E8 | 8 | Refresher `request`, `refreshNow`, `refreshTenant` | Plus `refreshAll()`, `enqueueAll()` and `followUp()` on the concrete `DnsSnapshotRefresher` (console, Scheduler bridge, writes) | Operator and bridge entry points stay out of the host-facing interface |
| E9 | 13 | `DnsSnapshotRefreshed` with audit | Event only; `dns.snapshot.refresh_failed` is audited | A good run changes nothing at the provider (the audit lists keys of section 13) |
| E10 | 13, 16 | Access-check events for the UI | Dispatched for **every** person check (services and pages) by the guard's event-dispatching checker, as a chain connection → zone → record where a deny at any level wins (audit ZFY-F2); names `nowo_dns_kit.{connection,zone,record}_access_check` | One decision point: a page and the service it calls cannot disagree; a connection deny covers everything below it |
| E11 | 15 | `ui.proxied_default` | Not added; `ui.layout`, `refresh.queue` added | The write dialogs (0.3.0) use it; dead keys are refused (D12) |
| E12 | 16 | FormKit forms, dialogs loaded on demand, e2e per profile | Symfony forms rendered through the host's / UiKit's form theme (FormKit not required); no dialogs (no write dialogs); profiles covered by kernel functional tests (`UiPagesTest`), the demo e2e covers the pages | Fewer required packages for an optional UI; the dialogs arrive with the 0.3.0 writes |
| E13 | 16 | `#[AsWriteUnit]` on relabel / remove actions | No `#[AsWriteUnit]` in the pages | The services own their units and refuse to run inside a host transaction (D8) |
| E14 | 16 | Zone detail as a show page | A list page of the zone's records with the zone facts above them | Records need the list's filters and paging |
| E15 | 8 | Reader methods need `View` | Lists filtered per object (ZFY-F1): connection denies in the zone query, zone and record denies on the page's rows (unfiltered, they still count in `total`). 0.2.1 (ZGB-L5, ZGE-M1): with a narrowing filter (search, status, expiry, record type) a person's matches are checked and read only as far as the requested page needs (2000 at most, `SEARCH_SCAN`); `total` counts permitted rows only, exactly when every match was read, else as a lower bound (`exactTotal: false`, `hasMore()`), and `truncated` marks a list cut at the cap (the pages say "refine the search"); the live lists filter zones and records per row too (ZGB-L4); deviation from REQ-UI-002 (refusals 403): a per-object deny on an object the person may not view (`View` refused on it) is "not found", 404, everywhere, while a refusal on a visible object stays 403, and a filter on a hidden connection lists nothing (ZGB-I2, ZGE-L2, ZGH-L3); `total` is exact only when the read ended without filling the page plus one row, else a lower bound made only of the request and the returned page (offset + rows shown + 1 when another permitted row was found), never a count of the rows read (ZGH-L1, ZGH-L2) | Exact per-row checks without one check per stored row; a page holds at most 200 rows; a total must never reveal whether, or how many, hidden rows match; bounded work per request; a hidden object must not be told apart from a missing one |
| E16 | 10 | Remove = mark + chunked delete + row in the call | The call only marks `removing` and blanks the sealed token in the same unit (0.2.1, ZGB-L3); the chunked purge runs off the request (Messenger `PurgeDnsConnection`, else `connection:purge` / Scheduler bridge; a cron is required without a Messenger purge), keyset-paged, refresh state first (ZFY-F4, ZFY-F9); a failed hand-off is logged, never a failed removal (ZGB-L1); every refresh unit locks the connection row and requires it active, so a refresh racing the purge leaves no row behind (ZGB-L2) | A large snapshot must never be deleted inside a web request (worker memory, timeouts); a token must not outlive its removal |


# Security

## Table of contents

- [Scope](#scope)
- [Attack surface](#attack-surface)
- [Threat model](#threat-model)
- [Mitigations](#mitigations)
  - [Tokens](#tokens)
  - [Outbound calls (SSRF)](#outbound-calls-ssrf)
  - [Tenancy and access](#tenancy-and-access)
  - [Writes](#writes)
- [Secrets & cryptography](#secrets--cryptography)
- [Logging](#logging)
- [Dependency and updates](#dependency-and-updates)
- [Accepted residual risks](#accepted-residual-risks)
- [Host-side hardening](#host-side-hardening)
- [Release security checklist (12.4.1)](#release-security-checklist-1241)
- [Reporting](#reporting)

## Scope

`nowo-tech/dns-kit-bundle` 0.2.x: the provider port and the Cloudflare adapter, tenant connections with sealed API
tokens, the zone / record services, the write log, events and audit, the console commands, and (0.2.0, opt-in) the
snapshot with its refresh and the read-only UiKit pages (`ui.enabled`). The pages get an **immediate** audit before
the 0.2.0 tag (contract section 20). The host owns its users, tenants,
permissions, plan gate, audit store and pages.

## Attack surface

| Entry | Who reaches it | Notes |
| --- | --- | --- |
| Application services (`DnsConnectionServiceInterface`, `DnsZoneServiceInterface`, `DnsRecordServiceInterface`) | Host code, with a `DnsCommandContext` | Guard first: tenant gate, then the access checker (deny by default) |
| Console commands | Operators with shell access | System contexts (person check skipped, gate kept); token from a hidden prompt or STDIN |
| Pages (0.2.0, `ui.enabled`) | Signed-in users behind the host's firewall | No user ⇒ the firewall's login / 401; guard and access checker on every action (deny by default) plus access-check events; CSRF Symfony form on every POST; ids restricted to UUIDs in the routes, foreign ids 404 |
| Messenger messages (0.2.0) | The host's transport | Ids and the reason only (no token); the handler runs a system context: the tenant gate applies |
| Outbound HTTP | The kit, to `api.cloudflare.com` only | Constant base URL, OutboundUrlGuard, no redirects, caps |
| Provider answers | Cloudflare (or a man in the middle) | Decoded with caps, mapped field by field, provider messages never read |
| Database rows | Anyone with database access | The token column holds only the sealed envelope |

## Threat model

| # | Threat | Impact | Mitigation | Test |
| --- | --- | --- | --- | --- |
| T1 | A token leaks through a log, an exception, an event, an audit entry, a dump, the profiler or a page | Full DNS takeover of the tenant's zones | Token value object with redacted dumps, no serialisation, `#[\SensitiveParameter]`; static messages; the kit's HTTP client has no logger and is not traced; a host client (`providers.cloudflare.http_client`, 0.3.1) is the host's choice: CONFIGURATION names the traps (framework `http_client`, profiler, logging decorators, `retry_failed`, proxies) and the build logs a warning for the framework client, a traced or a retrying client (0.3.2); views carry `tokenLast4` only | `SecretLeakCanaryTest`, `ValueObjectsTest::theTokenIsRedactedEverywhere`, `LayerDependencyTest::noHostFacingApiReturnsTheToken`, `HttpClientCheckPassTest` |
| T2 | A database dump exposes tokens | Same as T1 | AEAD seal (XChaCha20-Poly1305 or DoctrineEncrypt Halite / Defuse), keys from the environment only, AAD bound to tenant + connection | `SecretBoxesTest`, `TenantIsolationTest::aSealedTokenCopiedToAnotherTenantDoesNotOpen` |
| T3 | A tenant reaches another tenant's connection, zone or record | Cross-tenant DNS changes, data disclosure | Every lookup by `(tenant, id)` with a byte-exact re-check, binary NO PAD key columns, foreign id = "not found"; zones / records reached only with the tenant's own token | `TenantIsolationTest` |
| T4 | SSRF: a token sent to an attacker host or an internal address | Token theft, internal network access | Constant base URL (no configuration, database or request value), OutboundUrlGuard with private / loopback / link-local / metadata refused and the public address pinned, `max_redirects: 0`, ids validated before they reach a path, body URLs ignored | `SsrfTest`, `CloudflareClientTest` |
| T5 | A global API key (full account access) is stored | Larger blast radius than a scoped token | The 37-hex global-key shape is refused before any call; only `Authorization: Bearer` is ever sent | `ValueObjectsTest`, `LayerDependencyTest` (no `X-Auth-Key`) |
| T6 | A scripted or forged zone delete | Irreversible zone loss at Cloudflare | `Delete` permission, typed zone name compared with the provider's zone name in the service before any call, optional `zone_delete.require_no_records` | `ZoneRecordServiceTest::zonesAreCreatedListedDetailedAndDeleted` |
| T7 | A retried request repeats a write | Duplicate records / zones | Idempotency key reserved before the provider call, stored outcome replayed; "already exists / already gone" mapped after an exact lookup | `ZoneRecordServiceTest::idempotencyKeysReplayTheStoredOutcome`, `ConcurrencyTest` |
| T8 | A hostile or broken provider answer | Crash, memory exhaustion, injected text | Streamed body cap, JSON depth 16, envelope checked key by key, ids and names validated, texts cleaned and bounded, unknown record types skipped, provider messages never copied | `CloudflareClientTest::refusalsAreMappedByStatusAndCodeOnly`, `CloudflareProviderTest::theMapperRefusesMalformedObjects` |
| T9 | Slow or rate-limited provider ties up web workers | Denial of service | Idle timeout and total duration per call, no wait in a web request (429 answered at once with `Retry-After`), retries only in the console / Messenger, kill switch `outbound.enabled` | `CloudflareClientTest::aWebRequestNeverWaits` |
| T10 | A key loss or rotation mistake | Every token unusable / misread as invalid | Old keys keep opening, `secrets:rotate`, a missing key id is `DNS_014` (connection kept), not `DNS_013` | `SecretBoxesTest`, `RotationAndRacesTest` |
| T11 | Data leaks between requests in worker mode | Tenant or token crossing requests | Services hold configuration only; the token lives in a local variable for one call | `WorkerModeTest`, Igor, PHPStan FrankenPHP rules |
| T12 | A page lets a person act beyond their permission (0.2.0) | Unauthorised connection changes or DNS disclosure | Deny by default; ManageConnections for every connection action, View for lists and Refresh; the services check again; the access-check chain (connection → zone → record, a deny at any level wins) runs for every check; lists are filtered per object, the live lists included (0.2.1); a narrowed snapshot list counts only permitted rows and, when not read to its end, gives a lower bound only (no count oracle on hidden content, 0.2.1); objects the person may not view are not found (404), refusals on visible objects stay 403 | `UiPagesTest::listenerDeniesHideRowsAndBlockWrites`, `SnapshotUnitTest::accessCheckEventsLetListenersGrantOrDenyAndDenyWins`, `ZgbFoldInTest`, `ZgeFoldInTest` |
| T13 | Cross-site request forgery on the pages (0.2.0) | Removal, token replacement, refresh floods | Every POST is a Symfony form with its CSRF token (per action and connection); a refused token answers 422 | `UiPagesTest` (forged removal) |
| T14 | A token shown or kept by a page (0.2.0) | Token disclosure | Password field always empty, never echoed after an error or a *Test connection*, `autocomplete="off"`; only `last4` displayed | `UiPagesTest` (page scan for the token) |
| T15 | A refresh flood or overlapping runs (0.2.0) | Rate-limit exhaustion, inconsistent snapshot | The web action only requests (debounced, 202); one lease per connection; runs paced; caps on zones and records | `SnapshotRefreshTest`, `SnapshotRacesTest` |

## Mitigations

### Tokens

- `DnsApiToken`: 20-512 visible ASCII characters, the global-key shape refused; the plaintext lives in the frame of a
  suspended generator (not a property), so `var_dump()`, `print_r()`, `var_export()`, VarDumper, `(array)` casts and
  traces show nothing; `__toString()` and `jsonSerialize()` give `[redacted]`; clone and serialisation throw.
- A token is checked (`verifyToken`) before it is stored; only an active token is accepted.
- Only `token_last4` is readable; no getter returns the token or the sealed value; no opened token is cached.
- The console reads the token from a hidden prompt or the first line of STDIN, never from an argument.

### Outbound calls (SSRF)

Contract section 14: one host (`CloudflareClient::BASE_URL`), OutboundUrlGuard with `allowPrivate: false` forced on
the kit's own guard instance whatever the host configured, TLS verification on, no redirects, timeouts and size caps,
backoff only outside web requests, and the env-only kill switch `outbound.enabled`. A provider call inside an open
database transaction is refused (REQ-RUNTIME-003 rule 9).

### Tenancy and access

The guard runs first in every service method: the tenant gate (system runs included), then the access checker (deny
by default; the default role checker also requires the context's actor to be the signed-in user). A foreign or
unknown id, and a connection, zone or record the person may not even view (the permission is held, `View` on that
object is refused), answers `DNS_002` (404) in every service and page, never 403 (0.2.1); a refusal on an object the
person can view, the tenant gate and a refused permission as such answer 403. Two tenants may connect the same Cloudflare account (Q-DNS-14): the
token is the boundary at the provider.

### Writes

Provider calls run outside any transaction; the kit's short units only touch its write log and the connection row
(locked). A conflict after the provider changed answers `CONFLICT_002` and the event still goes out with
`snapshotSynced: false` ([CONCURRENCY.md](CONCURRENCY.md)).

## Secrets & cryptography

- Sodium box: XChaCha20-Poly1305 IETF, random 24-byte nonce per seal, AAD `nowo-dns-kit|v1|dns.token|<tenant>|<connection>`,
  envelope `v1.<key id>.<base64url(nonce ‖ ciphertext)>`, plaintext copies wiped with `sodium_memzero()`.
- Key id `removed` is reserved (it marks the blanked token of a removed connection) and refused in the configuration.
- Keys: `secrets.keys` (key id => base64 of 32 random bytes) and `secrets.current_key_id`, **from the environment
  only** (REQ-RUNTIME-004 rule 6); never in a database, never in a settings screen.
- DoctrineEncrypt bridge: only the authenticated Halite and Defuse encryptors (MysqlAes refused), the same AAD bound
  into the payload, rotation through key ids and profiles.
- SHA-256 is used for TXT fingerprints in events and audit and for idempotency request hashes (integrity, not secrecy).

## Logging

Static English messages; the PSR-3 context carries ids, actions and error codes only. Never a token (beyond its last
four characters on connection events), a provider message, a provider body or a TXT value. The kit's HTTP client is
created without a logger and is not registered with the profiler's HTTP panel.

## Dependency and updates

`composer audit` runs in CI on every cell and before each tag; Dependabot groups Composer, GitHub Actions and the demo
npm packages. The HTTP stack is Symfony HttpClient; the guard is `nowo-tech/outbound-url-guard-bundle`.

## Accepted residual risks

- **TXT fingerprints are unsalted** (`sha256:<hex>`, Q-DNS-6): a low-entropy TXT value (an SPF policy) can be guessed
  from its fingerprint; verification secrets are long random strings and stay unguessable.
- **The console `--actor` is free text**: an operator with shell access records any actor id in events and audit
  entries; shell access is trusted.
- **`HTTPS_PROXY`**: the kit's HTTP client honours the proxy variables; through a proxy the guard's IP pin does not
  apply (the proxy resolves), but the host is still the constant `api.cloudflare.com` and TLS is verified end to end.
  Do not set proxy variables you do not control.
- **Request bodies in traces**: a record's content (TXT included, never the token) is an argument of the client's
  frames; error trackers that capture trace arguments see it.
- **`Testing\FakeCloudflareApi` ships in `src/Testing`** (`@internal`, never registered as a service by the bundle).
- **The snapshot shows TXT content in clear** to anyone with `View` (Q-DNS-6 hashes it in events and audit only):
  verification or DKIM material in TXT records is readable by the tenant's viewers, as it is in public DNS.
- **The pages trust the firewall for authentication** and the access checker for authorisation: the default checker
  ignores the tenant; a multi-tenant host must alias a membership-aware checker before enabling the pages.
- **An unfiltered snapshot list counts hidden rows** in its total (contract E15): a person learns how many zones or
  records exist that they may not view, never their content (a narrowing filter counts permitted rows only).
- **A narrowed list's response time and its `truncated` flag depend on hidden matches** (the only signals left: the
  total's exactness never does, 0.2.1): the reader reads matches in batches of 200 until the requested page plus one
  permitted row is found (2000 at most), so many hidden matches make the request read more batches, and a page whose
  permitted rows run out before the cap within a window full of hidden matches says `truncated`. This reveals only
  that many hidden rows match, coarsely (per batch of 200), never their content.
- **Filtered list pages cost more**: one filtered page reads at most 10 store pages and runs at most 2000 access
  checks; hosts may want to rate-limit the filtered list pages (per user or IP) in front of the kit.
- **A removed connection's snapshot waits for the purge**: its token is blanked at removal, but its zone and record
  rows stay (hidden) until the Messenger purge or `nowo:dns-kit:connection:purge` runs; without a Messenger purge
  (`refresh.queue: none`, or `auto` with no bus) a cron for `connection:purge` is required.

## Host-side hardening

- Keep `NOWO_DNS_KIT_KEYS` in the secret store of your platform; back it up (a lost key makes every token unusable:
  replace the tokens).
- Do not send exceptions with traces of the kit's frames to external error trackers with argument capture on; the
  token parameters are `#[\SensitiveParameter]`, but configure your tracker to honour it.
- Give Cloudflare tokens the narrowest permissions ([CLOUDFLARE.md](CLOUDFLARE.md)).
- Multi-tenant hosts: alias a membership-aware access checker; the default one checks roles, never the tenant.
- Hosts serving HTTP from the `cli` SAPI (RoadRunner, Swoole, ReactPHP): set `outbound.backoff: never`.
- Route the refresh message (`RefreshDnsConnection`) to an asynchronous transport: on a synchronous one the run
  happens inside the request that asked for it.
- Put `ui.path_prefix` behind `access_control` (`IS_AUTHENTICATED`) in addition to the kit's own checks.

## Release security checklist (12.4.1)

Confirm before each 0.x tag and 1.0.0 in the release PR or tag note:

| # | Item | How |
| --- | --- | --- |
| 1 | SECURITY.md current | This file and [`.github/SECURITY.md`](../.github/SECURITY.md) (supported versions) |
| 2 | `.env` ignored | `.gitignore` covers `.env`; the demo ships `.env.example` with empty keys (generated on first start) |
| 3 | No secrets in the repository | No credential in code, tests, fixtures, demos or docs; test tokens are fakes generated at runtime |
| 4 | Safe configuration and recipe | Deny by default (every permission list empty), no unauthenticated access, keys from the environment |
| 5 | Input / output | Value objects validated, provider answers capped and mapped, exact identifiers, console never echoes a token |
| 6 | Dependencies | `composer audit` clean (CI and before the tag) |
| 7 | No secrets in logs | Canary test green; static messages |
| 8 | Cryptography | AEAD with context-bound AAD, env-only keys, rotation tested |
| 9 | Permissions and exposure | Guard matrix and tenant-isolation tests green; no HTTP surface in 0.1 |
| 10 | Limits / DoS | Timeouts, duration and size caps, no web-request backoff, connection cap |
| 11 | AI security audit (REQ-SEC-004) | Immediate audit of the slice (secrets, SSRF, tenant isolation) recorded with a passing grade, every blocking finding fixed |

## Reporting

See [`.github/SECURITY.md`](../.github/SECURITY.md): report privately to **hectorfranco@nowo.tech**, never in a public
issue.

# Configuration

## Table of contents

- [Full reference](#full-reference)
- [Settings table (REQ-RUNTIME-004)](#settings-table-req-runtime-004)
- [Settings provider](#settings-provider)
- [Secrets](#secrets)
  - [Key rotation](#key-rotation)
- [Security](#security)
- [Snapshot and refresh (0.2.0)](#snapshot-and-refresh-020)
- [Pages (0.2.0)](#pages-020)
- [Host ports](#host-ports)
- [HTTP client (0.3.1)](#http-client-031)
  - [What a host client can still do (0.3.2)](#what-a-host-client-can-still-do-032)
- [Timeouts](#timeouts)
- [Rules checked at build time](#rules-checked-at-build-time)
- [Translations](#translations)
- [Not configurable](#not-configurable)

## Full reference

```yaml
nowo_dns_kit:
    doctrine:
        entity_manager: null        # entity manager whose connection holds the kit tables (null: the default one)
        table_prefix: nowo_         # '' or [a-z][a-z0-9_]{0,15}
        mapping: xml                # xml | attribute (read-only mapping of the two tables)
    providers:
        cloudflare:
            enabled: true
            http_client: null       # 0.3.1: service id of an HttpClientInterface (null: the kit's own nowo_dns_kit.http_client)
    gate: null                      # service id of a DnsTenantGateInterface (default: every tenant enabled)
    tenant_resolver: null           # service id of a DnsTenantResolverInterface (default: the single tenant "default")
    actor_resolver: null            # service id of a DnsActorResolverInterface (default: the security user identifier)
    settings_provider: null         # service id of a DnsKitSettingsProviderInterface (default: this configuration)
    instance_settings:
        enabled: false              # runtime settings from the Instance Settings section "dns_kit" (IS ^1.25)
    audit:
        fail_mode: log              # log | strict (runtime setting)
        sink: null                  # service id of a DnsAuditSinkInterface
        auditkit: true              # AuditKit bridge when AuditKit is installed and registered
        log_level: info             # debug | info | notice | warning (PSR-3 sink)
    secrets:
        box: null                   # null (sodium), doctrine_encrypt, or a DnsSecretBoxInterface service id
        keys: {}                    # '%env(json:NOWO_DNS_KIT_KEYS)%': key id => base64 of 32 random bytes
        current_key_id: null        # '%env(NOWO_DNS_KIT_CURRENT_KEY_ID)%'
        doctrine_encrypt:
            profile: null           # DoctrineEncrypt profile that seals (null: the default one)
            key_id: doctrine_encrypt
            allow_custom: false     # accept an encryptor other than Halite / Defuse (must be authenticated)
            previous: {}            # key id => profile of tokens sealed before a rotation
    outbound:
        enabled: true               # kill switch (env-only security control)
        backoff: auto               # auto (only the cli SAPI waits and retries) | always | never (bootstrap)
        timeout: 10                 # 1..60 s, idle timeout of one call
        max_duration: 20            # 1..120 s, total duration of one call
        max_response_bytes: 8388608 # 64 KiB .. 64 MiB
        retries: 2                  # 0..5, console / Messenger only
        max_backoff_seconds: 60     # 0..300
        max_requests_per_second: 3  # 1..20, pacing of one refresh run (per connection)
    limits:
        max_connections_per_tenant: 10   # 1..100
        max_zones_per_connection: 1000   # 1..10000 (a refresh reading more fails with DNS_012)
        max_records_per_zone: 10000      # 1..100000 (a refresh reading more fails with DNS_012)
    zone_delete:
        require_no_records: false
    snapshot:                       # 0.2.0
        enabled: false              # bootstrap: maps the three snapshot tables, registers refresh, reader, commands
        tombstone_days: 30          # 0..365, deleted zones kept as tombstones
        stale_after_hours: 24       # 1..720, the UI marks an older snapshot as stale
    refresh:                        # 0.2.0
        queue: auto                 # auto (Messenger when a bus exists) | messenger | none (bootstrap)
        debounce_seconds: 20        # 0..600, one message per connection in this window
        lease_seconds: 300          # 60..3600, lease of a run (extended while it progresses)
        scheduler:
            enabled: false          # bootstrap: the schedule "nowo_dns_kit" (symfony/scheduler + cron-expression)
            cron: '17 */6 * * *'
    ui:                             # 0.2.0, optional pages
        enabled: false              # bootstrap: needs snapshot.enabled, Twig, symfony/form, security-csrf, UiKit
        path_prefix: /dns
        layout: null                # Twig layout of the pages (null: UiKit's admin layout)
    security:                       # REQ-UI-002 canonical keys of the default access checker
        access_roles: [ROLE_ADMIN]
        access_checker: null        # null (role-based), allow_all (demos, needs allow_unauthenticated) or a service id
        allow_unauthenticated: false
        dashboard_roles: []         # View
        manage_roles: []            # Create / Edit / Delete
        settings_roles: []          # Manage connections
```

`ui.proxied_default` of contract section 15 waits for the write dialogs (0.3.0): the strict tree refuses dead keys.

## Settings table (REQ-RUNTIME-004)

`DnsKitSettings::definitions()` declares the same list in code (a test keeps both in step). **Runtime** settings may
come from `.env` (this configuration) or from a database (Instance Settings or the host's provider); **env-only**
settings never come from a database.

| Setting | Type | Default | Secret | Source |
| --- | --- | --- | --- | --- |
| `outbound.enabled` | bool | `true` | no | **env-only** (security control; an invalid value is off) |
| `outbound.backoff` | enum auto / always / never | `auto` | no | **env-only** (bootstrap; `never` on RoadRunner / Swoole / ReactPHP) |
| `outbound.timeout` | int 1..60 | `10` | no | env or DB |
| `outbound.max_duration` | int 1..120 | `20` | no | env or DB |
| `outbound.max_response_bytes` | int 65536..67108864 | `8388608` | no | env or DB |
| `outbound.retries` | int 0..5 | `2` | no | env or DB |
| `outbound.max_backoff_seconds` | int 0..300 | `60` | no | env or DB |
| `outbound.max_requests_per_second` | int 1..20 | `3` | no | env or DB |
| `limits.max_connections_per_tenant` | int 1..100 | `10` | no | env or DB |
| `limits.max_zones_per_connection` | int 1..10000 | `1000` | no | env or DB |
| `limits.max_records_per_zone` | int 1..100000 | `10000` | no | env or DB |
| `snapshot.tombstone_days` | int 0..365 | `30` | no | env or DB |
| `snapshot.stale_after_hours` | int 1..720 | `24` | no | env or DB |
| `refresh.debounce_seconds` | int 0..600 | `20` | no | env or DB |
| `refresh.lease_seconds` | int 60..3600 | `300` | no | env or DB |
| `zone_delete.require_no_records` | bool | `false` | no | env or DB (an invalid value is on) |
| `audit.fail_mode` | enum log / strict | `log` | no | env or DB (an invalid value is `strict`) |
| `secrets.keys` | map | — | **yes** | **env-only** (root encryption keys) |
| `secrets.current_key_id` | string | — | **yes** | **env-only** |
| `secrets.box` | service id | `null` | no | **env-only** (bootstrap) |
| `secrets.doctrine_encrypt` | map | see above | no | **env-only** (bootstrap) |
| `doctrine` | map | see above | no | **env-only** (bootstrap) |
| `providers.cloudflare.enabled` | bool | `true` | no | **env-only** (bootstrap) |
| `providers.cloudflare.http_client` | service id | `null` | no | **env-only** (bootstrap, 0.3.1) |
| `security` | map | see above | no | **env-only** (REQ-UI-002; bootstrap) |
| `audit.sink` | service id | `null` | no | **env-only** (bootstrap) |
| `audit.auditkit` | bool | `true` | no | **env-only** (bootstrap) |
| `gate` | service id | `null` | no | **env-only** (bootstrap) |
| `tenant_resolver` | service id | `null` | no | **env-only** (bootstrap) |
| `actor_resolver` | service id | `null` | no | **env-only** (bootstrap) |
| `settings_provider` | service id | `null` | no | **env-only** (bootstrap) |
| `instance_settings.enabled` | bool | `false` | no | **env-only** (bootstrap) |
| `snapshot.enabled` | bool | `false` | no | **env-only** (bootstrap: tables, refresh, reader) |
| `refresh.queue` | enum auto / messenger / none | `auto` | no | **env-only** (bootstrap) |
| `refresh.scheduler` | map | see above | no | **env-only** (bootstrap) |
| `ui` | map | see above | no | **env-only** (bootstrap) |

Tenant tokens are **not** settings (contract F9): no environment variable, no settings row, no fallback.

## Settings provider

The kit asks `DnsKitSettingsProviderInterface::settings()` on every use (no compile-time decision on `%env()%`
values) and clamps every value it receives (`DnsKitSettings::fromArray()`, REQ-RUNTIME-004 rule 9): an integer out of
range is clamped, a wrong type gives the default, and the safeguards fail closed: `outbound.enabled` (off),
`audit.fail_mode` (strict) and `zone_delete.require_no_records` (on).

- Default: `ConfiguredDnsKitSettingsProvider` (this configuration).
- `instance_settings.enabled: true`: `InstanceSettingsDnsKitSettingsProvider` reads the overridden fields of the
  section `dns_kit` (`outbound_timeout`, `outbound_max_duration`, …, `audit_fail_mode`) and falls back to the
  configuration; `outbound.enabled` always comes from the configuration. The section is registered when
  NowoInstanceSettingsBundle is.
- Your own provider: `settings_provider: App\Dns\MySettingsProvider` (or alias the interface).

## Secrets

The default box seals with sodium and needs both keys from the environment:

```bash
php -r 'echo json_encode(["k2026" => base64_encode(random_bytes(32))]), PHP_EOL;'   # NOWO_DNS_KIT_KEYS
```

```dotenv
NOWO_DNS_KIT_KEYS='{"k2026":"…"}'
NOWO_DNS_KIT_CURRENT_KEY_ID=k2026
```

Without keys (and without `secrets.box`) the container build fails: the kit never stores a token it cannot seal. In
the `prod` environment a literal `secrets.keys` map is refused too: only an `%env()%` value is accepted, so the keys
never sit in the compiled container.
`secrets.box: doctrine_encrypt` uses the DoctrineEncrypt bridge (an authenticated Halite or Defuse profile).

### Key rotation

1. Add a new key id to `NOWO_DNS_KIT_KEYS` and point `NOWO_DNS_KIT_CURRENT_KEY_ID` at it (keep the old key).
2. Run `bin/console nowo:dns-kit:secrets:rotate`: every token sealed under another key is re-sealed under its row
   version. Exit 1 lists skipped (changed meanwhile: run again), invalid (the token no longer opens: the connection is
   marked invalid) and unavailable (its key id is not configured) rows.
3. Remove the old key only when the command exits 0.

DoctrineEncrypt: add a profile with the new key, set `doctrine_encrypt.profile` and a new `key_id`, list the old key
id and profile in `doctrine_encrypt.previous`, then run the same command.

## Security

`ConfigurableDnsAccessChecker` (default): the security token's role names (so an authenticator that narrows the
roles is respected) must include one of `access_roles`, then one of the permission's roles; the role hierarchy
applies; the user must be the context's actor. Every permission list is empty by default (nobody). **It ignores the
tenant**: a multi-tenant host must alias a membership-aware checker (`security.access_checker`).

## Snapshot and refresh (0.2.0)

`snapshot.enabled: true` maps three tables (`<prefix>dns_zone_snapshot`, `<prefix>dns_record_snapshot`,
`<prefix>dns_refresh_state`; [INSTALLATION.md](INSTALLATION.md#reference-ddl)) and registers the refresher, the reader
(`DnsSnapshotReaderInterface`), the commands `nowo:dns-kit:refresh` and `nowo:dns-kit:snapshot:purge`, and the
Messenger handler. Writes then stamp the snapshot, accept `expectedVersion` and request a follow-up refresh.

| Need | Configure |
| --- | --- |
| Refresh in the background | Messenger installed (`refresh.queue: auto`) and route `Nowo\DnsKitBundle\Bridge\Messenger\RefreshDnsConnection` to an **asynchronous** transport (`framework.messenger.routing`); run `messenger:consume` |
| No Messenger | `refresh.queue: none` (or Messenger absent): requests are recorded; cron `bin/console nowo:dns-kit:refresh --all --requested` every minute or so |
| Scheduled refresh of every tenant | `refresh.scheduler.enabled: true` (`symfony/scheduler`, `dragonmantank/cron-expression`), consume `scheduler_nowo_dns_kit`; or cron `nowo:dns-kit:refresh --all` |
| Tombstone purge | cron `nowo:dns-kit:snapshot:purge` daily |
| Removed connections | Messenger: route `Nowo\DnsKitBundle\Bridge\Messenger\PurgeDnsConnection` to an async transport; **without a Messenger purge (`refresh.queue: none`, or `auto` with no message bus) a cron `nowo:dns-kit:connection:purge` is required** (every few minutes; the Scheduler bridge runs it too). The token is blanked at removal; the snapshot waits for the purge |

**Routing (Messenger).** Route `RefreshDnsConnection` and `PurgeDnsConnection` to an **asynchronous** transport: with
no routing, Messenger handles them synchronously and the refresh would run inside the web request that asked for it.
Do not put the `doctrine_transaction` middleware on the bus that carries them: the kit refuses to call the provider
inside a transaction (`LogicException`, REQ-RUNTIME-003 rule 9); the handler turns that into an unrecoverable failure
so Messenger does not retry it in a loop.

`refresh.queue: messenger` without a message bus, `refresh.scheduler.enabled` without Scheduler, Messenger or
cron-expression, and `refresh.scheduler.enabled` with `refresh.queue: none` (the schedule sends messages) fail the
container build with the reason.

## Pages (0.2.0)

`ui.enabled: true` (with `snapshot.enabled`) registers the pages; import their routes:

```yaml
# config/routes/nowo_dns_kit.yaml
nowo_dns_kit:
    resource: '@NowoDnsKitBundle/Resources/config/routes.php'
```

Put `ui.path_prefix` behind your firewall (`access_control` with `IS_AUTHENTICATED`); the pages deny by default
through the access checker and its events ([USAGE.md](USAGE.md#pages)). They need `symfony/twig-bundle`,
`symfony/form`, `symfony/security-csrf` and `nowo-tech/ui-kit-bundle` ^2.77 (`twig/extra-bundle` and
`twig/string-extra` are requirements of the kit); a missing one fails the build with its name, and so does form CSRF
protection switched off (`framework.csrf_protection`, `framework.form.csrf_protection`). The templates live in the
Twig namespace `@NowoDnsKitBundle`, registered only with the pages on; to override one see
[USAGE.md](USAGE.md#overriding-templates-req-twig-001).

## Host ports

| Port | Key | Default |
| --- | --- | --- |
| `DnsAccessCheckerInterface` | `security.access_checker` | role-based checker |
| `DnsTenantGateInterface` | `gate` | every tenant enabled |
| `DnsTenantResolverInterface` | `tenant_resolver` | single tenant `default` |
| `DnsActorResolverInterface` | `actor_resolver` | security user identifier |
| `DnsSecretBoxInterface` | `secrets.box` | sodium with the environment keys |
| `DnsAuditSinkInterface` | `audit.sink` | AuditKit when installed, else a PSR-3 line (channel `dns_kit`) |
| `DnsKitSettingsProviderInterface` | `settings_provider` | this configuration |
| `DnsProviderInterface` | tag `nowo_dns_kit.provider` (autoconfigured) | Cloudflare |
| `DnsRefreshQueueInterface` (0.2.0) | `refresh.queue` or alias | Messenger when a bus exists, else deferred |
| `DnsSnapshotStoreInterface`, `DnsDataEraserInterface`, `DnsSleeperInterface` (0.2.0) | alias | DBAL / clock |

## HTTP client (0.3.1)

The Cloudflare adapter sends every call through the service **`nowo_dns_kit.http_client`**
(`ServiceDefinitions::HTTP_CLIENT`). By default it is the kit's own client (`HttpClient::create()`, no logger, not
traced by the profiler). A host that wants the calls in its own logs or third-party call view can either:

- **decorate** it (`#[AsDecorator('nowo_dns_kit.http_client')]` or `decorates: nowo_dns_kit.http_client`), or
- **replace** it with `providers.cloudflare.http_client: <service id of an HttpClientInterface>` (the kit's id
  becomes an alias of yours; a scoped client from `framework.http_client.scoped_clients` works).

Either way the kit still sets every request option itself: the constant base URL, the address pinned by
OutboundUrlGuard (private networks refused), `max_redirects: 0`, TLS verification, the timeouts from the settings and the
streamed body cap. The optional key is additive: with no change the kit behaves as in 0.3.0.

### What a host client can still do (0.3.2)

The token travels in the `Authorization: Bearer` header of every call, and request and response bodies hold zone
and record content. The kit cannot control these parts of a host client:

- **Tracing and logging (ZMY-L1).** Do not point `providers.cloudflare.http_client` at the framework client
  `http_client`, and do not use any client the profiler traces:
  - in debug, the profiler wraps every framework client (`http_client` and the scoped clients) in a
    `TraceableHttpClient`, which stores each request's options, headers included, in the profiler data;
  - a logging decorator of the framework client (yours or a package's) wraps the kit's calls too, and whatever
    it logs of the headers or bodies lands in your logs.

  To see the calls in your logs, keep the kit's own client and **decorate `nowo_dns_kit.http_client`** with a
  decorator that replaces the `Authorization` header with a fixed mask and stores no bodies:

  ```php
  #[AsDecorator('nowo_dns_kit.http_client')]
  final class RedactingDnsHttpClient implements HttpClientInterface
  {
      use DecoratorTrait; // Symfony\Component\HttpClient\DecoratorTrait

      public function __construct(HttpClientInterface $client, private LoggerInterface $logger)
      {
          $this->client = $client;
      }

      public function request(string $method, string $url, array $options = []): ResponseInterface
      {
          // Method and URL only: never $options['headers'] (the token) and never $options['body'] (record content).
          $this->logger->info('DNS kit call {method} {url}', ['method' => $method, 'url' => $url]);

          return $this->client->request($method, $url, $options);
      }
  }
  ```

  The decorator keeps no per-request state (worker mode). A decorator that records calls for later
  display must store a redacted copy of the headers.
- **Retries (ZMY-L2).** Do not set `retry_failed` on the client you configure. A `RetryableHttpClient` repeats a
  request on 429, 5xx and transport errors for every method by default, `POST` included, so a zone or a record can
  be created twice, and its retries come on top of the kit's own backoff (`outbound.retries`). The kit already
  retries what is safe to retry.
- **Proxy (ZMY-I1).** A client with a default `proxy` sends the calls through that proxy: the address pinned by
  OutboundUrlGuard no longer decides which peer the connection reaches, and a TLS-inspecting proxy sees the token in
  clear. Every Symfony client, the kit's own included, also takes a proxy from the `https_proxy` / `HTTPS_PROXY` /
  `all_proxy` environment variables unless `no_proxy` covers `api.cloudflare.com`. The host is the constant
  Cloudflare API name, so a proxy cannot change the target. Use a proxy only if you trust it with the token.

**Build-time warnings.** At container build the kit follows `nowo_dns_kit.http_client` through aliases, decorators
and the clients they wrap, and writes a warning to the container's compiler log when the chain is or wraps the
framework client `http_client`, holds a `TraceableHttpClient`, or holds a `RetryableHttpClient`. In debug the kernel
writes that log to `<build dir>/<container class>Compiler.log`, and the profiler's log panel lists it under the
container compilation logs. The warnings never fail the build and change no service. The kit's own client,
undecorated, gives none.

Limits of the check (0.3.3):

- It follows explicit wiring only: a service argument, an alias, a decorator, a scoped client or a named autowiring
  alias. A host wrapper service whose `HttpClientInterface` argument is filled by autowiring is not seen, because the
  arguments are resolved later in the container build; such a wrapper around the framework client, a traced client
  or a retrying client gets no warning. Wire the wrapped client explicitly, or follow the rules above by hand.
- The warnings appear only in a debug build (the compiler log is written in debug). A `retry_failed` set only for
  `prod` (`when@prod`) is not reported; the rule "no `retry_failed` on the configured client" applies in every
  environment. The kit logs nothing at runtime for this.

## Timeouts

REQ-RUNTIME-001: every provider call has an idle timeout (`outbound.timeout`) and a total cap
(`outbound.max_duration`); retries and their waits happen only in the console (the `cli` SAPI, Messenger consumers
included) and never exceed `outbound.max_backoff_seconds`. **`outbound.backoff`** decides who may wait: `auto` reads
the SAPI on every call (FrankenPHP and PHP-FPM serve as `frankenphp` / `fpm-fcgi` and never wait); a host that serves
HTTP from the `cli` SAPI (RoadRunner, Swoole, ReactPHP) must set `never`, or its web requests would sleep and retry;
`always` is for dedicated workers only. The DNS lookup of OutboundUrlGuard runs in a bounded
child process (2 s). Write units replay at most three times with short jittered pauses.

## Rules checked at build time

- `security.access_checker: allow_all` needs `allow_unauthenticated: true`.
- `doctrine.table_prefix` matches `[a-z][a-z0-9_]{0,15}` or is empty; ranges of every integer.
- `secrets.box: null` needs `secrets.keys` and `secrets.current_key_id`; `doctrine_encrypt` needs DoctrineEncrypt;
  `instance_settings.enabled` needs Instance Settings.
- `ui.enabled` and `refresh.scheduler.enabled` need `snapshot.enabled`; `refresh.scheduler.enabled` refuses
  `refresh.queue: none`; `ui.enabled` needs form CSRF protection; `refresh.scheduler.cron` has five fields;
  `ui.path_prefix` is empty or a path like `/dns`; the packages above for Messenger, Scheduler and the pages.

## Translations

Domain `NowoDnsKitBundle`, locales en, es, it, fr, pt, de, nl, ca, eu, gl: `error.<DNS code>` (hints for the error
codes), `error.reason.<reason>` (the `DnsValidationException` reasons), `settings.*` (the Instance Settings
section) and `ui.*` (the 0.2.0 pages). Override a key in `translations/NowoDnsKitBundle.<locale>.yaml` of your application.

## Not configurable

- The base URL `https://api.cloudflare.com/client/v4/` (contract section 14; REQ-RUNTIME-004 rule 8 by construction).
- Private-network access, redirects and TLS verification of the kit's calls.
- The token: never a setting, never from the environment.

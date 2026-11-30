# Configuration

## Table of contents

- [Full reference](#full-reference)
- [Settings table (REQ-RUNTIME-004)](#settings-table-req-runtime-004)
- [Settings provider](#settings-provider)
- [Secrets](#secrets)
- [Security](#security)
- [Host ports](#host-ports)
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
        cloudflare: { enabled: true }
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
    limits:
        max_connections_per_tenant: 10   # 1..100
    zone_delete:
        require_no_records: false
    security:                       # REQ-UI-002 canonical keys of the default access checker
        access_roles: [ROLE_ADMIN]
        access_checker: null        # null (role-based), allow_all (demos, needs allow_unauthenticated) or a service id
        allow_unauthenticated: false
        dashboard_roles: []         # View
        manage_roles: []            # Create / Edit / Delete
        settings_roles: []          # Manage connections
```

The snapshot, refresh and UI keys of contract section 15 arrive with 0.2.0; until then the strict tree refuses them.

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
| `limits.max_connections_per_tenant` | int 1..100 | `10` | no | env or DB |
| `zone_delete.require_no_records` | bool | `false` | no | env or DB (an invalid value is on) |
| `audit.fail_mode` | enum log / strict | `log` | no | env or DB (an invalid value is `strict`) |
| `secrets.keys` | map | — | **yes** | **env-only** (root encryption keys) |
| `secrets.current_key_id` | string | — | **yes** | **env-only** |
| `secrets.box` | service id | `null` | no | **env-only** (bootstrap) |
| `secrets.doctrine_encrypt` | map | see above | no | **env-only** (bootstrap) |
| `doctrine` | map | see above | no | **env-only** (bootstrap) |
| `providers.cloudflare.enabled` | bool | `true` | no | **env-only** (bootstrap) |
| `security` | map | see above | no | **env-only** (REQ-UI-002; bootstrap) |
| `audit.sink` | service id | `null` | no | **env-only** (bootstrap) |
| `audit.auditkit` | bool | `true` | no | **env-only** (bootstrap) |
| `gate` | service id | `null` | no | **env-only** (bootstrap) |
| `tenant_resolver` | service id | `null` | no | **env-only** (bootstrap) |
| `actor_resolver` | service id | `null` | no | **env-only** (bootstrap) |
| `settings_provider` | service id | `null` | no | **env-only** (bootstrap) |
| `instance_settings.enabled` | bool | `false` | no | **env-only** (bootstrap) |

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

## Translations

Domain `NowoDnsKitBundle`, locales en, es, it, fr, pt, de, nl, ca, eu, gl: `error.<DNS code>` (hints for the error
codes), `error.reason.<reason>` (the `DnsValidationException` reasons) and `settings.*` (the Instance Settings
section). Override a key in `translations/NowoDnsKitBundle.<locale>.yaml` of your application.

## Not configurable

- The base URL `https://api.cloudflare.com/client/v4/` (contract section 14; REQ-RUNTIME-004 rule 8 by construction).
- Private-network access, redirects and TLS verification of the kit's calls.
- The token: never a setting, never from the environment.

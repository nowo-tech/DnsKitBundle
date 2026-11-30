# FrankenPHP worker audit (`resetKernel = false`)

## Table of contents

- [Scope](#scope)
- [Findings](#findings)
- [Worker test](#worker-test)
- [Static analysis](#static-analysis)
- [Host rules](#host-rules)

## Scope

Audited revision: the 0.1.0 pull request (`feat/0.1.0`). Every service of `src/` in a FrankenPHP worker that keeps the
kernel alive and does **not** reset it between requests (REQ-RUNTIME-002).

## Findings

| Service | State | Verdict |
| --- | --- | --- |
| Application services, guard, registry, executor, rotation | constructor-injected collaborators only | stateless |
| `CloudflareClient`, `CloudflareDnsProvider` | HTTP client, guard, settings port, backoff | stateless: the token, the response and the body live in locals of one call |
| `SodiumDnsSecretBox`, `DoctrineEncryptDnsSecretBox` | configured keys / profiles only | stateless: no opened token cached |
| DBAL stores, write runner | connection, table names, transaction-doctrine unit | stateless: each unit re-reads what it changes |
| Default ports (settings, gate, resolvers, checker, audit sink, publisher) | configuration, token storage reference | stateless: the actor is read on every call |
| Settings | `DnsKitSettingsProviderInterface::settings()` asked on every use | no memo |
| `Backoff` | `outbound.backoff` (`auto` decides `canWait()` from the SAPI **on every call**) | never decided at container build (built in the CLI, used in the web); `never` for RoadRunner / Swoole / ReactPHP hosts |

There is no memo, no static mutable state and no request-scoped data in a service. `src/Testing` (fake API, contract
test kit) is excluded from Igor: it is test tooling and stateful by design.

## Worker test

`tests/Integration/Worker/WorkerModeTest.php`: one booted kernel (no debug), two tenants on two Cloudflare accounts,
500 calls alternating the tenants: each tenant only ever sees its own connection and zones, the other tenant's
connection id is "not found" on every call, and memory grows less than 2 MiB over the last 450 calls.

## Static analysis

PHPStan level max with `nowo-tech/phpstan-frankenphp` (`ruleset-classic`, `ruleset-worker-strict`,
`ruleset-hardening`): no blocking sleep in request code (the retry wait goes through the Symfony clock and runs only
in the console), no superglobals. Igor (`composer igor`): 152 services, all stateless; four findings are
false positives on method names (`add`, `append`, `remove` of DBAL-backed collaborators and a closure handed to the
write runner, which calls it and keeps nothing) and carry `@igor-ignore` with that reason.

## Host rules

- Do not keep a `DnsApiToken` or a `ConnectionView` in a service property of your own.
- Do not call the services inside a transaction (the kit refuses provider calls there).

# Demo with FrankenPHP (worker mode)

## Table of contents

- [Run it in development](#run-it-in-development)
- [What the demo shows](#what-the-demo-shows)
- [Run it in production mode](#run-it-in-production-mode)
- [Services](#services)
- [PHP version policy](#php-version-policy)
- [Worker and classic mode](#worker-and-classic-mode)
- [Development tools](#development-tools)
- [Bundle registration](#bundle-registration)
- [Makefile targets](#makefile-targets)
- [Timeouts](#timeouts)
- [Troubleshooting](#troubleshooting)

## Run it in development

```bash
cd demo/symfony8
make up       # http://localhost:8281 (bound to 127.0.0.1); last line: "Demo started at: http://localhost:8281"
make setup    # composer install + database schema
make seed     # adds the demo connection: a random fake token piped into connection:add (idempotent)
make down
```

From the repository root: `make -C demo up-symfony8`, `make demo-smoke` (boots the demo, expects HTTP 200 on `/`,
REQ-TEST-011), `make test-e2e` (Playwright, demo running) and `make demo-screenshots` (refreshes
`docs/images/demo/*.webp`).

## What the demo shows

The demo shows the bundle's own pages (0.2.0, `/dns`), the console and an overview page built on the kit's services:

- **Fake Cloudflare API** (`config/services.yaml`): the kit's `nowo_dns_kit.http_client` is a `MockHttpClient` on
  `Nowo\DnsKitBundle\Testing\FakeCloudflareApi`, which accepts any well-formed token on one demo account with three
  zones (`example.com` with A, AAAA, MX, TXT and CAA records, `example.org` pending, `münchen.example`). No request
  leaves the demo and no real token exists; OutboundUrlGuard still runs on every call with a static public DNS answer
  (`nowo_dns_kit.dns_lookup`).
- **Root key**: the entrypoint writes a random `NOWO_DNS_KIT_KEYS` into `.env` on the first start (env-only; nothing
  secret is committed).
- **Console** (inside `make shell`): `bin/console nowo:dns-kit:connection:list`, `nowo:dns-kit:zones:list <id>`,
  `nowo:dns-kit:connection:check <id>`, `nowo:dns-kit:schema-check`; `make seed` pipes a random fake token into
  `nowo:dns-kit:connection:add "Demo Cloudflare" --actor=admin`.
- **Bundle pages** (`/dns`, *Connections* and *Zones* in the menu): the snapshot is on (`snapshot.enabled`) and the
  pages too (`ui.enabled`); there is no Messenger, so *Refresh* records a request that `make refresh`
  (`nowo:dns-kit:refresh --all --requested`) runs; `make seed` refreshes once after adding the connection.
- **Home page** (`/`): deny by default; sign in as `admin` (views and manages) or `viewer` (views), password `demo`,
  to see the tenant's connections (`****last4` only) and their zones live. The login is a FormKit form.

## Run it in production mode

The image is the same; the environment decides:

1. Copy `.env.example` to `.env` and set `APP_ENV=prod`, `APP_DEBUG=0`, `FRANKENPHP_MODE=worker` and a real
   `DATABASE_URL`.
2. Install without dev packages and warm the cache:

   ```bash
   docker compose run --rm --no-deps --entrypoint composer php install --no-dev --optimize-autoloader --no-interaction
   docker compose run --rm --no-deps --entrypoint php php bin/console cache:warmup --env=prod
   ```

3. Start it: `docker compose up -d`. The entrypoint keeps `docker/frankenphp/Caddyfile` (worker mode). Hot Reload, Twig
   Inspector, the Web Profiler and the Debug bundle are registered for `dev` / `test` only.
4. Put the server behind your TLS proxy, or set `SERVER_NAME` to your domain so Caddy obtains a certificate.

## Services

| Service | Image | Notes |
| --- | --- | --- |
| `php` | `dunglas/frankenphp:1-php8.5-alpine` | Symfony 8.1; the bundle mounted from the repository root through a Composer path repository; public DNS servers pinned for Composer |
| `db` | `mysql:8.4` (no host port, REQ-DEMO-006) | Demo credentials on the private Compose network (nothing secret in the repository) |

## PHP version policy

Symfony 8 demos run on the **newest PHP minor published in the official FrankenPHP images** that the demo's
`require.php` (`>=8.4,<8.7`) allows: today PHP **8.5**. The demo pins Symfony `8.1.*` (`extra.symfony.require`,
REQ-DEMO-012). When FrankenPHP ships a newer PHP and the constraint allows it, the image moves in a follow-up change
(REQ-DEMO-010).

## Worker and classic mode

`FRANKENPHP_MODE` lives in `.env` (template `.env.example`, default `worker`) and Compose passes it to the container;
it is not baked into the image.

- `worker` (default): `docker/frankenphp/Caddyfile`, `php_server { hot_reload; worker { file /app/public/index.php;
  watch } }`. The kernel boots once and is kept alive between requests, **without a kernel reset**: the setting the
  bundle is built and tested for ([FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md)).
- `classic`: the entrypoint uses `docker/frankenphp/Caddyfile.dev` (plain `php_server { hot_reload }`, one process per
  request).

Switch by editing `.env` and recreating the container (`docker compose up -d`); a plain `restart` does not reload the
environment and no rebuild is needed. `APP_SECRET` is generated into `.env` by the entrypoint on the first start.

## Development tools

| Tool | Package (`require-dev`) | Registered for |
| --- | --- | --- |
| Web Profiler (toolbar, `/_profiler`) | `symfony/web-profiler-bundle` | `dev`, `test` |
| Debug (`dump()` server) | `symfony/debug-bundle` | `dev` |
| Nowo Twig Inspector | `nowo-tech/twig-inspector-bundle` | `dev`, `test` |
| Nowo Hot Reload (`config/packages/dev/nowo_hot_reload.yaml`) | `nowo-tech/hot-reload-bundle` | `dev`, `test` |

`config/packages/dev/twig.yaml` turns the Twig cache off and `docker/php-dev.ini` sets `opcache.revalidate_freq=0`, so
changes show on refresh.

## Bundle registration

```php
// demo/symfony8/config/bundles.php
Nowo\DnsKitBundle\NowoDnsKitBundle::class => ['all' => true],
```

`config/packages/nowo_dns_kit.yaml` reads the root key from the environment and maps the roles (every signed-in user
views, `ROLE_ADMIN` manages; the bundle default is nobody); the single tenant `default` and the security actor are the
bundle defaults. The shell is UiKit's demo layout with its default theme (no CSS
framework, no CDN; REQ-DEMO-014); the login form uses the FormKit `demo` profile (REQ-DEMO-015).

## Makefile targets

`make -C demo/symfony8 help` lists them: `up`, `down`, `restart`, `build`, `ensure-up`, `install`, `setup`,
`db-schema`, `shell`, `logs`, `cache-clear`, `update-bundle`, `update-deps` (REQ-MAKE-008), `test` (container, Twig
and `nowo:dns-kit:schema-check`), `test-coverage` (the same lint: the demo has no PHPUnit suite), `verify` (HTTP 200 on `/`), `seed`,
`release-check` (`update-bundle`, `test`, `verify`), `test-e2e`, `demo-screenshots`.

## Timeouts

The demo's only outbound calls go to the in-memory fake (no network). In a host, every provider call has the kit's
idle timeout and total duration cap (`outbound.timeout`, `outbound.max_duration`), a web request never waits on a rate
limit, and retries run only in the console or Messenger; keep `outbound.max_duration` below PHP `max_execution_time`,
itself below Caddy's `servers.timeouts.write` ([CONFIGURATION.md](CONFIGURATION.md#timeouts)).

## Troubleshooting

- `Demo not ready (HTTP 000)` right after `make up`: the first `composer install` runs inside the container; wait and
  run `make up` again.
- Composer DNS errors on WSL: the Compose file pins public DNS servers for the `php` service.
- `make seed` says the connection already exists: it was added on an earlier run (the label is unique per tenant).
- `The DNS kit secret key is not available`: `.env` lost `NOWO_DNS_KIT_KEYS`; remove the line, restart (a new key is
  generated) and add the connection again.
- Changes not visible in worker mode: `watch` restarts the workers on file changes; if a change is still not picked
  up, switch to `FRANKENPHP_MODE=classic` and recreate the container.
- No toolbar: check `APP_ENV=dev` and `APP_DEBUG=1` in `.env`, then recreate the container.

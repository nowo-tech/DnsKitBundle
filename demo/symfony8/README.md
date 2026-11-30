# DNS Kit Bundle demo (Symfony 8.1, FrankenPHP worker, MySQL 8.4)

```bash
make up      # http://localhost:8281 (127.0.0.1 only)
make setup   # composer install + database schema
make seed    # adds the demo connection: a random fake token piped into nowo:dns-kit:connection:add (idempotent)
make down
```

Bundle 0.1.0 is console + services, so the demo shows both:

- **Fake Cloudflare API**: the kit's HTTP client is a `MockHttpClient` on `Nowo\DnsKitBundle\Testing\FakeCloudflareApi`
  (`config/services.yaml`), which accepts any well-formed token on one demo account holding three zones
  (`example.com` with A, AAAA, MX, TXT and CAA records, `example.org` pending, `münchen.example`). No request leaves
  the demo and no real token exists anywhere; the outbound guard still runs (with a static public DNS answer).
- **Sealed tokens**: the sodium root key is generated into `.env` by the entrypoint on the first start
  (`NOWO_DNS_KIT_KEYS`, env-only); the token is checked, sealed, and only its last four characters are ever shown.
- **Console** (run inside `make shell`): `bin/console nowo:dns-kit:connection:list`,
  `nowo:dns-kit:zones:list <id>`, `nowo:dns-kit:connection:check <id>`, `nowo:dns-kit:schema-check`.
- **Home page** (`/`): deny by default; sign in as `admin` (views and manages) or `viewer` (views), password `demo`, to
  see the tenant's connections (`DnsConnectionServiceInterface::list`) and their zones live
  (`DnsZoneServiceInterface::listLive`).

FrankenPHP **worker mode** is the default (`FRANKENPHP_MODE=worker` in `.env`; `classic` + `docker compose up -d` to
switch). Dev stack: WebProfiler, DebugBundle, Twig Inspector, Hot Reload (dev/test only). See
[docs/DEMO-FRANKENPHP.md](../../docs/DEMO-FRANKENPHP.md).

```bash
make test             # lint:container, lint:twig, nowo:dns-kit:schema-check
make verify           # HTTP 200 on /
make test-e2e         # Playwright (official image), after make up
make demo-screenshots # refresh ../../docs/images/demo/*.webp
```

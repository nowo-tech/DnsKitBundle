# PSR compliance

Package: `nowo-tech/dns-kit-bundle` (`symfony-bundle`)

| PSR | Status | Notes |
| --- | --- | --- |
| PSR-1 / PER Coding Style (PSR-12 successor) | **Adopted** | PHP-CS-Fixer (`@PER-CS` + `@PER-CS:risky`, `@Symfony`), `make cs-check` in CI |
| PSR-4 Autoloading | **Adopted** | `Nowo\DnsKitBundle\` maps to `src/`, `Nowo\DnsKitBundle\Tests\` to `tests/` |
| PSR-3 Logger | **Adopted** | Channel `dns_kit`; static messages with structured context (ids, action, error code); never a token, a provider message or a body; default audit sink |
| PSR-14 Event dispatcher | **Adopted** | Domain events are plain classes dispatched after the bundle's unit (ids, action, values with TXT hashed) through `Psr\EventDispatcher\EventDispatcherInterface` |
| PSR-20 Clock | **Adopted** | Check, write and event instants read an injected clock (`MockClock` in tests); the retry wait uses the Symfony clock's `sleep()` |
| PSR-11 Container | **N/A** | Providers arrive as a tagged iterator; no service pulls the container |
| PSR-6 / PSR-16 Cache | **N/A** | No cache: an opened token is never cached ([SECURITY.md](SECURITY.md)) |
| PSR-18 HTTP client | **Not adopted** | The Cloudflare adapter uses Symfony's `HttpClientInterface` (streaming with a size cap, `max_duration`, `resolve` pinning from OutboundUrlGuard), which PSR-18 cannot express |
| PSR-7 / PSR-15 / PSR-17 | **N/A** | No controller in 0.1 |

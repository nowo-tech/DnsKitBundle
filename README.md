# DnsKitBundle

Symfony bundle to manage DNS zones and records through a provider port, with Cloudflare as the first adapter.

- Multi-tenant connections (organization or personal account), several per tenant.
- Cloudflare API tokens only, stored encrypted and never shown back.
- Outbound calls only to `api.cloudflare.com`, with timeouts, no redirects and rate-limit backoff.
- Id-based events after commit for every write (TXT values hashed).
- Host ports for access checks, tenant gate and actor resolution (DDD / hexagonal friendly).

> **Status:** under construction. The first release (0.1.0) is in progress; nothing is installable yet.

## License

MIT, see [LICENSE](LICENSE).

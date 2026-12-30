# Roadmap

## Table of contents

- [0.1.0](#010)
- [0.2.0](#020)
- [0.3.0](#030)
- [Later](#later)
- [1.0.0](#100)

## 0.1.0

Port, Cloudflare adapter, connections with sealed tokens, services with guard, events and audit, write log and
idempotency, settings port, console, contract test kit, demo. Immediate audit: secrets, SSRF, tenant isolation.

## 0.2.0

Contract section 9 and 16 (Q-DNS-9, Q-DNS-10, Q-DNS-12): snapshot tables (zones, records, refresh state), leased and
chunked fetch-first refresh with a Messenger handler (the web action enqueues, 202) and a Scheduler bridge, pacing per
connection, the snapshot reader, zone tombstones for 30 days and their purge, `connection:purge`, `tenant:erase`,
`expectedVersion` checks on the snapshot rows, and the optional read-only UiKit UI (connections with *Test
connection*, zone list and detail, refresh state) with its access-check events. Immediate audit: the permissions UI.
Built in the 0.2.0 draft PR; its deviations are listed in [CONTRACT.md section 25](CONTRACT.md#25-020-build-deviations).

## 0.3.0

UI write dialogs (add zone / record, edit, delete with the typed name), unless the owner moves them into 0.2.0.

## Later

- A second provider (Route 53 or Hetzner) through the conformance suite (Q-DNS-5).
- **BIND export before a zone delete** (Q-DNS-3 b, kept as an option at the host application's request, 2026-12-02).
- Cloudflare's batch record endpoint; MailKit / Uptime helpers (SPF, DKIM, DMARC checks; the host application follow-up).

## 1.0.0

After the host application adoption: `bundle-req-audit` at 100 % and REQ-SEC-004.

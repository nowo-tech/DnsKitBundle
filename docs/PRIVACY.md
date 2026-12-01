# Privacy (GDPR)

## Table of contents

- [Role of the bundle](#role-of-the-bundle)
- [What the kit stores](#what-the-kit-stores)
- [Events, logs and audit](#events-logs-and-audit)
- [Erasure](#erasure)
- [Host checklist](#host-checklist)

## Role of the bundle

The kit is a processor tool inside the host: it stores what the host's users enter (connection labels, provider
tokens) and ids of what they change at the DNS provider. DNS data itself is public by nature; the provider (Cloudflare)
is a separate processor of the host's tenants.

## What the kit stores

| Table | Personal data | Notes |
| --- | --- | --- |
| `dns_connection` | `created_by`, `updated_by` (actor ids), the label (tenant text) | the token only sealed; `token_last4` in clear |
| `dns_write_log` | `actor_id` | ids, action, record type, outcome, error code; never a record value |
| `dns_zone_snapshot` (0.2.0, `snapshot.enabled`) | none | zone names, name servers, registrar, account name, plan, SSL mode, expiry: public DNS / account metadata |
| `dns_record_snapshot` (0.2.0) | possibly, inside record content (an e-mail in a TXT / CAA `iodef`) | public DNS data, TXT in clear, shown only with `View`; the latest snapshot only (no history, Q-DNS-10) |
| `dns_refresh_state` (0.2.0) | none | status, times, error code and detail (HTTP status, provider numeric codes; never a body) |

## Events, logs and audit

Events and audit entries carry the tenant, the actor id, provider ids, the record type and name, and values with TXT
replaced by `sha256:` fingerprints (Q-DNS-6): TXT may hold verification or DKIM material. Logs carry ids and codes only.

## Erasure

- Removing a connection deletes its row and its sealed token; its write-log rows (ids only) stay as the trail of the
  writes made.
- With the snapshot on, removing a connection blanks its sealed token at once (same unit as the `removing` mark,
  0.2.1) and hides it everywhere; its snapshot and row are then deleted in chunks off the request: by the Messenger
  purge message, else by `nowo:dns-kit:connection:purge` (or the Scheduler bridge). **Without a Messenger purge
  (`refresh.queue: none`, or `auto` with no message bus) a cron running `nowo:dns-kit:connection:purge` is
  required**: until it runs, the removed connection's snapshot (zone and record data, no token) stays in the
  database.
- Deleted zones stay as tombstones for `snapshot.tombstone_days` (default 30), then `nowo:dns-kit:snapshot:purge`
  deletes them with their records.
- **Tenant erasure** (account deletion): `bin/console nowo:dns-kit:tenant:erase <tenant> --force` deletes every row
  of the tenant (connections with their sealed tokens, snapshot, refresh states, write log) in chunks. Nothing is
  deleted at the provider.
- Actor ids: a host erasing a user replaces `created_by` / `updated_by` / `actor_id` with its own pseudonym (plain
  `UPDATE` on the two tables), or erases the tenant.

## Host checklist

- Record Cloudflare as a sub-processor when tenants connect accounts.
- Keep audit retention aligned with your policy (the AuditKit bridge follows AuditKit's retention).
- Do not log request bodies of the pages that collect tokens.

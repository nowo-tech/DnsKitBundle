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

Record contents are not stored in 0.1.0 (the 0.2.0 snapshot will store public DNS data, TXT included, visible only
with the `View` permission).

## Events, logs and audit

Events and audit entries carry the tenant, the actor id, provider ids, the record type and name, and values with TXT
replaced by `sha256:` fingerprints (Q-DNS-6): TXT may hold verification or DKIM material. Logs carry ids and codes only.

## Erasure

- Removing a connection deletes its row and its sealed token; its write-log rows (ids only) stay as the trail of the
  writes made.
- Actor ids: a host erasing a user replaces `created_by` / `updated_by` / `actor_id` with its own pseudonym (plain
  `UPDATE` on the two tables), or deletes the tenant's rows. A `tenant:erase` command arrives with the snapshot in
  0.2.0.

## Host checklist

- Record Cloudflare as a sub-processor when tenants connect accounts.
- Keep audit retention aligned with your policy (the AuditKit bridge follows AuditKit's retention).
- Do not log request bodies of the pages that collect tokens.

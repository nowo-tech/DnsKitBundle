# Feature Specification: snapshot, refresh and read-only pages (0.2.0)

**Feature branch**: `feat/0.2.0-snapshot`
**Created**: 2026-12-02
**Status**: Built for 0.2.0 (draft PR); merged into [`001-baseline`](../001-baseline/spec.md) as US-08..10,
FR-SNAP-001..005, FR-UI-001..002
**Input**: [docs/ROADMAP.md](../../docs/ROADMAP.md) "0.2.0", [docs/CONTRACT.md](../../docs/CONTRACT.md) sections 9, 10
and 16, owner answers Q-DNS-9, Q-DNS-10, Q-DNS-12 ([docs/QUESTIONS.md](../../docs/QUESTIONS.md)).

## Summary

Hosts show DNS zones and records without calling the provider on page load. A stored snapshot per connection is
refreshed by a leased, chunked, fetch-first run that a web action only requests (202); Messenger, the Scheduler bridge
or the console run it. Deleted zones stay as tombstones for 30 days. Optional UiKit pages list connections (with
*Test connection*), zones and records, and the refresh state; every person check dispatches an access-check event.

## Scope

| In | Out (0.3.0 or later) |
| --- | --- |
| Snapshot tables, refresher, reader, pacing, tombstones and purge, `connection:purge`, `tenant:erase` | Zone / record write dialogs in the pages (0.3.0) |
| `expectedVersion` on zone and record writes (snapshot rows) | A history of refreshes (Q-DNS-10 b) |
| Messenger handler, Scheduler bridge, deferred queue | A cross-worker shared rate bucket (risk R3) |
| Pages: connections, zones, zone records, refresh state; access-check events | BIND export before a zone delete (Q-DNS-3 b) |

## Acceptance scenarios

1. **Given** a connection with zones, **when** a refresh runs, **then** zones, records, SSL mode and registrar expiry
   (or their gaps) are stored and `DnsSnapshotRefreshed` is dispatched.
2. **Given** a stored snapshot, **when** a run fails (401, 403, 429, 5xx, cap), **then** the rows stay, the state says
   `failed` with code, time and phase, and `dns.snapshot.refresh_failed` is audited; a 401 marks the connection invalid.
3. **Given** a run holding the lease, **when** another run starts, **then** it is skipped; an expired lease is taken
   over and the old holder can no longer write.
4. **Given** a run in progress, **when** a write changes a zone, **then** the run leaves that zone alone and the
   write's follow-up refresh settles it.
5. **Given** a zone deleted at the provider, **when** a run completes, **then** the zone is a tombstone for
   `snapshot.tombstone_days`, then `snapshot:purge` deletes it with its records.
6. **Given** a removal interrupted after `removing` was committed, **when** `connection:purge` runs, **then** the
   snapshot and the row are deleted; meanwhile the connection is "not found" everywhere.
7. **Given** the pages, **when** a guest, a viewer, a manager or a gated tenant opens them, **then** login / 401, list
   only, full connection management, 403 "not included"; a foreign id answers 404; a forged POST is refused.

## Requirements

FR-SNAP-001..005 and FR-UI-001..002 in [`001-baseline/spec.md`](../001-baseline/spec.md#snapshot-and-refresh-020).
Deviations from the contract text are listed in [CONTRACT.md section 25](../../docs/CONTRACT.md#25-020-build-deviations).

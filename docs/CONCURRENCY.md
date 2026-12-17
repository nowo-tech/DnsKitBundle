# Concurrency (REQ-RUNTIME-003)

## Table of contents

- [Principles](#principles)
- [Write paths](#write-paths)
- [Idempotency](#idempotency)
- [Conflict answers](#conflict-answers)
- [Refresh run (0.2.0)](#refresh-run-020)
- [Race tests](#race-tests)
- [Accepted residual risk](#accepted-residual-risk)

## Principles

- **No HTTP under a lock or a transaction** (rule 9): every provider call runs before or after the kit's units; a
  provider call while a transaction is open on the kit's connection is refused with a `LogicException`, so a host
  cannot wrap it in `#[AsWriteUnit]` by mistake. Relabel and remove make no provider call but are refused there too
  (ZFN-L4): their events and audit entries must follow the commit, and a host transaction could still roll back.
- **Short DBAL units** (rule 1): `DbalWriteRunner` = transaction-doctrine `WriteUnit` (3 attempts, jitter, replay after
  a deadlock, lock-wait timeout or serialization failure) around `DoctrineTransactionRunner::forConnection()`
  (savepoint-aware nesting, leftover levels rolled back). No entity manager is flushed, cleared or reset (rule 2).
- **Exact keys** (rule 5): binary NO PAD key columns on MySQL / MariaDB and a byte-exact PHP re-check of every row read
  by key.
- **Replays hold no state**: the work closures re-read what they change; actors come from the call's context.

## Write paths

| Write path | Provider call | Unit(s) | Control | Conflict answer |
| --- | --- | --- | --- | --- |
| Add connection | `verifyToken` **before** the unit | 1 | unique `(tenant_id, label_key)`; per-tenant slot: unique `(tenant_id, slot)`, first free slot, a concurrent taker makes it try the next; each insert attempt under a savepoint | duplicate label `DNS_001`; cap `DNS_012`; lock `CONFLICT_001` |
| Replace token / relabel | `verifyToken` before (replace) | 1 | `UPDATE … WHERE id AND tenant_id AND version`; refused inside an open transaction (ZFN-L4) | 0 rows `DNS_010`; lock `CONFLICT_001` |
| Remove connection | none | 1 | `DELETE … WHERE id AND tenant_id AND version`; refused inside an open transaction (ZFN-L4) | 0 rows `DNS_010` (or `DNS_002` when gone) |
| Recheck token | `verifyToken` before | 1 | applied only when its `checked_at` is newer; **bumps the version** (ZFN-L2) | — |
| Mark invalid / scope missing (after a 401 / 403) | — | 1 | conditional `UPDATE`, **bumps the version** (ZFN-L2): a relabel or re-seal read before it is stale, never writes the old status back | — |
| Create / delete zone, create / update / delete record | **first, outside any unit** | 0-1 before (idempotency reservation) + 1 after | after: `SELECT … FOR UPDATE` of the connection row (the per-connection lock), then the write-log row | lock after the provider succeeded: `CONFLICT_002` (event still sent with `snapshotSynced: false`) |
| Failed provider call | — | 1 | write-log row (or the reservation freed for a transient failure); a 401 marks the connection invalid, a 403 flips the scope to Missing | a lock here is logged, the provider failure is thrown |
| Secret rotation | none | 1 per connection | `UPDATE … WHERE version` | skipped, reported, run again |
| Snapshot of a write (0.2.0) | — (after the provider call) | in the write's final unit, after the connection lock | upsert / tombstone / delete the row by its unique key; `local_written_at = now`, version + 1; the zone is marked written too | as the write (`CONFLICT_002`) |
| `expectedVersion` of a zone / record write (0.2.0) | none (checked **before** the provider call) | — | the snapshot row's `version` | `DNS_010`, nothing sent |
| Remove connection with the snapshot on (0.2.0) | none | 1 (`removing`, version, sealed token blanked) in the call; then, off the request (Messenger `PurgeDnsConnection`, `connection:purge`, Scheduler bridge): chunks of 500 (refresh state first, then records, zones) + 1 (row) | `removing` hides the connection everywhere; deleting the refresh state first makes a running refresh lose its lease; writes landing meanwhile write no snapshot row; a purge hand-off that fails is logged, the removal stays committed (0.2.1) | stale `DNS_010`; a purge conflict is retried (Messenger) or left to `connection:purge` (the console removal then exits 0 with "purge pending") |
| Refresh lease / extend / finish / fail (0.2.0) | — | tiny units | the connection row locked first and required active (0.2.1), then a conditional `UPDATE` on `lease_until` / `lease_holder` (insert-or-ignore of the state row under a savepoint) | held ⇒ the run is skipped; a lock on the lease ⇒ skipped; connection no longer active ⇒ skipped, no state row created |
| Refresh apply / sweep (0.2.0) | fetched **before**, no transaction | 1 per zone + 1 per 500 records + sweep chunks of 500 | each unit locks the connection row (required active, 0.2.1: a removal commits before the unit or waits for it, so the purge never runs beside it) and then the state row, and checks the run still holds the lease; upserts by unique keys; a zone with `local_written_at` ≥ the fetch start is left alone (zone row, records, sweep) | lost lease or connection no longer active ⇒ the run stops (skipped); a lock ⇒ run `failed` (`CONFLICT_001`) |
| Request a refresh (0.2.0) | none | 1 tiny | the connection row locked and required active (0.2.1), then `requested_at` debounce (`refresh.debounce_seconds`); no message while a run holds the lease: the run sends one at its end, whether it succeeded, failed or lost its lease | `CONFLICT_001` |
| Purges / tenant erase (0.2.0) | none | chunks of 500 | ids selected by keyset paging (`key > last ORDER BY key LIMIT 500`, tenant re-checked in PHP), deleted by id; the removal loop pages by id over the raw rows (a malformed row never ends it early, 0.2.1) and never stalls on a row it cannot delete; the Scheduler tick sends its refresh requests before it purges and logs a purge conflict | replayed; a final conflict exits 1 (run again) |

## Idempotency

`DnsCommandContext::$idempotencyKey` (8-64 characters, unique per tenant): before the provider call the kit inserts a
`pending` write-log row under the key in its own short unit. The unique index decides:

- the first caller holds the key and calls the provider; its final unit writes `done` or `failed`;
- a repeat with a `done` key returns the stored ids (`replayed: true`) without calling the provider;
- a repeat with a `failed` key throws the stored error code again;
- a repeat while the first call runs answers `DNS_015` (409); a `pending` row is taken over (one conditional update)
  only after `DnsWriteExecutor::staleSeconds()`: 3 calls × (every retry at `max_duration` + every wait at
  `max_backoff_seconds`) + 60 s, at least 300 s (600 s with the defaults), so the first call has surely ended;
- the first caller's final unit updates the reservation only while it still holds it (`id` and `pending`); if it was
  taken over, the first caller answers `CONFLICT_002` and publishes **no** event and no audit entry (the taker reports
  the write) — audit ZFN-L1;
- the same key with another request (another action, connection, zone, record or input) answers `DNS_001`
  (`idempotency_key_reused`);
- a transient failure (rate limit, provider down, key not loaded) frees the key.

Without a key, retries are safe by mapping: "identical record exists" → exact `findRecords` → returned as created
(`alreadyExisted`); "zone exists" → `findZoneByName` in the same account → returned (`alreadyExisted`); a 404 on
delete → success (`alreadyGone`).

## Conflict answers

- `CONFLICT_001`: transaction-doctrine's `ConcurrencyConflict` (not committed, `Retry-After`) reaches the host's
  responder unchanged.
- `CONFLICT_002`: a `ConcurrencyConflict` with `committed: true` and no `Retry-After` when the provider already changed
  but the bookkeeping could not commit; the event and the audit entry are still sent (`snapshotSynced: false`).
- Domain conflicts use their own codes (`DNS_007`, `DNS_010`, `DNS_015`) and never the `X-Conflict-Code` header.

## Refresh run (0.2.0)

Contract section 9.2: **lease** (tiny unit; generation + 1; held ⇒ skipped), **fetch** with no transaction and no lock
(paced at `outbound.max_requests_per_second` per connection, the lease extended every 50 calls), **apply** zone by zone
(one unit for the zone, one per 500 records, each first locking the connection row, which must still be active, then
checking the lease; the same lock order as a write's bookkeeping), **sweep** a zone's unseen records once its
records were fully fetched and the unseen zones (tombstones) once every zone was handled, **finish** or **fail**. A
failed run keeps the snapshot as it was plus the chunks already applied (each internally consistent). A refresh never
reverts a newer write: a zone written locally at or after the fetch start (second precision, the safe side) is left
to the write's own follow-up refresh. The run's pacer and counters live in a per-run object (worker mode).

## Race tests

`tests/Integration/Database/ConcurrencyTest.php` (two connections; MySQL 8.4, MariaDB 11.4 and PostgreSQL 17 in the
CI "Databases" job; skipped on SQLite) asserts the answer, the stored data and that both connections stay usable:

| Test | Race |
| --- | --- |
| `twoAddsWithTheSameLabelNeverDuplicate` | A holds an uncommitted connection with the label; B waits (`CONFLICT_001`), then `label_duplicate`; one row |
| `theTenantCapHoldsUnderConcurrentAdds` | cap 1, A holds the slot uncommitted; B waits, then `DNS_012`; one row |
| `aRacingIdempotencyKeyNeverCallsTheProviderTwice` | A holds the key's reservation; B waits (`CONFLICT_001`) with no provider call, then `idempotency_key_reused` |
| `aPendingReservationAnswersInProgress` | a pending key answers `DNS_015` |
| `aProviderWriteUnderAHeldConnectionLockAnswersConflict002` | A holds the connection row lock; B's record create changes the provider once, answers `CONFLICT_002`, the event says `snapshotSynced: false` |
| `aRelabelRacingAnotherEditIsStaleNotLost` | A relabels uncommitted; B waits, then `DNS_010`; A's label kept |

`SnapshotRacesTest` (same matrix) asserts that a lease being taken by another connection makes a run skip (never two
runs of one connection) and that a committed removal hides the zones from another worker at once.
`SnapshotRefreshTest` covers held / expired / lost leases, a failed extension, a write during a run, debounce and
the follow-up request on SQLite with a sleeper that steps in between provider calls.

`BookkeepingTest` drives the same paths on SQLite with a runner that fails chosen units (every write answers
`CONFLICT_002`; a conflict while recording a failure keeps the provider failure; a simulated slot race takes the next
slot).

## Accepted residual risk

- Two concurrent writes to the **same record** at Cloudflare are serialised only by Cloudflare (last writer wins,
  contract F7, risk R5); with the snapshot on, `expectedVersion` stops stale forms.
- Pacing is per run and per connection; parallel runs of different connections that share one Cloudflare user share
  its rate limit, and the provider's 429 stays the authority (risk R3).
- A `CONFLICT_002` leaves the write-log row missing for that write; the provider is the source of truth and the event
  says `snapshotSynced: false`.

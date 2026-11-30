# Concurrency (REQ-RUNTIME-003)

## Table of contents

- [Principles](#principles)
- [Write paths](#write-paths)
- [Idempotency](#idempotency)
- [Conflict answers](#conflict-answers)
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

`BookkeepingTest` drives the same paths on SQLite with a runner that fails chosen units (every write answers
`CONFLICT_002`; a conflict while recording a failure keeps the provider failure; a simulated slot race takes the next
slot).

## Accepted residual risk

- Two concurrent writes to the **same record** at Cloudflare are serialised only by Cloudflare (last writer wins,
  contract F7, risk R5); the 0.2.0 snapshot `version` will stop stale forms.
- A `CONFLICT_002` leaves the write-log row missing for that write; the provider is the source of truth and the event
  says `snapshotSynced: false`.

# Tasks: snapshot, refresh and read-only pages (0.2.0)

All done in the 0.2.0 draft PR unless marked otherwise.

- [x] T001 Domain: `ZoneSnapshotId`, snapshot views, filters, page request, refresh enums, report, events
      `DnsSnapshotRefreshed` / `DnsSnapshotRefreshFailed`, ports `DnsSnapshotStoreInterface`, `DnsDataEraserInterface`,
      `DnsRefreshQueueInterface`, `DnsSleeperInterface`; settings (pacing, caps, tombstones, debounce, lease).
- [x] T002 Storage: three read-only entities + XML twins mapped only with `snapshot.enabled`; DBAL store and eraser;
      schema-check columns; binary key columns.
- [x] T003 Application: `DnsSnapshotRefresher` (lease, paced fetch, chunked apply, sweep, finish / fail, follow-up),
      `RefreshPacer`, `DnsSnapshotReader`, `DnsSnapshotMaintenance`; zone / record writes stamp the snapshot and check
      `expectedVersion`; chunked connection removal.
- [x] T004 Bridges: Messenger message, handler and queue; Scheduler schedule and fan-out handler; deferred queue.
- [x] T005 Console: `refresh`, `snapshot:purge`, `connection:purge`, `tenant:erase`.
- [x] T006 Pages: route loader, controller, page factory, forms, templates, 10 locales; access-check events and the
      event-dispatching checker.
- [x] T007 Tests: refresh, services, reader, maintenance, races (MySQL / MariaDB / PostgreSQL), unit, DI, console,
      pages; 100 % coverage.
- [x] T008 Docs: CONTRACT (section 25), CONFIGURATION, USAGE, CONCURRENCY, PRIVACY, SECURITY, INSTALLATION, UPGRADING,
      CHANGELOG, ARCHITECTURE; demo pages.
- [ ] T009 Immediate audit of the permissions UI (contract section 20; owner / auditor, after the PR).
- [x] T010 0.2.1: delta audit ZGB folded in (purge hand-off guarded, refresh units lock the connection row and
      require it active, sealed token blanked at removal, live lists filtered per row, exact totals of narrowed lists,
      scheduled tick refreshes before it purges, raw keyset paging of removals, hidden zone 404, console removal exit 0
      on a purge conflict); `ZgbFoldInTest`; CONTRACT E15 / E16, UPGRADING "To 0.2.1".
- [x] T011 0.2.1: delta audit ZGE folded in (narrowed lists read as far as the page needs with a lower-bound total,
      `truncated` notice past 2000 matches; object-level denies 404 everywhere; tick purges even when requests fail;
      invalid connection mid-run recorded as failed; purge-once note; key id `removed` reserved); `ZgeFoldInTest`.

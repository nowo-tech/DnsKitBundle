# Architecture

## Table of contents

- [Layers](#layers)
- [Ports](#ports)
- [Layer rules](#layer-rules)
- [Architecture checks](#architecture-checks)
- [Flow of a record write](#flow-of-a-record-write)
- [Flow of a refresh (0.2.0)](#flow-of-a-refresh-020)
- [Persistence](#persistence)
- [Host kinds](#host-kinds)

## Layers

```
src/Domain/{Value,Dto,Enum,Port,Event,Exception,Model,Settings}   plain PHP: no Symfony / Doctrine / HTTP types
src/Application/                       services, guard, provider registry, write bookkeeping, rotation, snapshot
                                       refresher / reader / maintenance and the per-run pacer (ports only)
src/Infrastructure/Cloudflare/         HTTP client, adapter, mapper, error mapper, backoff (the only HTTP code)
src/Infrastructure/Dbal/               stores (connections, write log, snapshot, eraser), write runner, value conversions
src/Infrastructure/Doctrine/           read-only entities (Entity\, SnapshotEntity\) + mapping listener (XML twins in
                                       Resources/config/doctrine and doctrine-snapshot)
src/Infrastructure/Secret/             sodium secret box
src/Infrastructure/Support/            default adapters (settings, gate, tenant, audit sink, publisher, ids, sleeper,
                                       deferred refresh queue)
src/Infrastructure/Symfony/            DI (composition root), console, security, events, optional pages (controller,
                                       forms, page factory, route loader; templates in Resources/views)
src/Bridge/{DoctrineEncrypt,AuditKit,InstanceSettings,Messenger,Scheduler}/   optional packages
src/Testing/                           provider contract test kit, fake Cloudflare API, static DNS answer
```

## Ports

| Port | Kind | Default |
| --- | --- | --- |
| `DnsProviderInterface` | provider SPI | Cloudflare adapter |
| `DnsAccessCheckerInterface`, `DnsTenantGateInterface`, `DnsTenantResolverInterface`, `DnsActorResolverInterface` | host | role checker, always enabled, single tenant, security user |
| `DnsSecretBoxInterface` | host / infrastructure | sodium (env keys); DoctrineEncrypt bridge |
| `DnsAuditSinkInterface` | host | PSR-3 line; AuditKit bridge |
| `DnsKitSettingsProviderInterface` | host (REQ-RUNTIME-004) | configuration; Instance Settings bridge |
| `DnsConnectionStoreInterface`, `DnsWriteLogInterface`, `DnsWriteRunnerInterface` | storage | DBAL |
| `DnsEventPublisherInterface`, `DnsIdGeneratorInterface` | infrastructure | PSR-14 dispatcher, UUIDv7 |
| `DnsSnapshotStoreInterface`, `DnsDataEraserInterface` (0.2.0) | storage | DBAL |
| `DnsRefreshQueueInterface` (0.2.0) | infrastructure | Messenger bridge when a bus exists, else deferred |
| `DnsSleeperInterface` (0.2.0) | infrastructure | Symfony clock |
| `DnsSnapshotReaderInterface`, `DnsSnapshotRefresherInterface` (0.2.0) | application services | snapshot reader / refresher |

## Layer rules

- Domain depends on PSR contracts and `nowo-tech/transaction-contract` only; Application on Domain and the same.
- Only `Infrastructure\Cloudflare` (and the test kit's fake, and the composition root) names an HTTP client.
- Only bridges name optional packages; nothing in `src/` depends on `src/Testing`.
- No `persist(`, `flush(`, `clear(` or `resetManager(` in `src/`; entities are read-only mappings.
- Public surface: interfaces, `final readonly` value objects / DTOs, enums; nothing for a host to extend.

## Architecture checks

- `deptrac.yaml` (REQ-ARCH-002): layers Domain, Application, Infrastructure, UI (console / security / events /
  pages; the only layer with UiKit and Twig), DependencyInjection, Bridge (also Messenger / Scheduler), Testing, plus
  vendor layers; violations, uncovered dependencies and unassigned classes
  fail (`composer deptrac`, CI "PHPStan" job).
- `tests/Architecture/LayerDependencyTest.php`: no entity-manager writes, HTTP only in the adapter, no global-key
  header, and no host-facing public method or property returns the token or the sealed value.

## Flow of a record write

1. `DnsKitGuard`: tenant gate, then the access checker (person calls).
2. Connection loaded by `(tenant, id)` (foreign: `DNS_002`); input checked against the provider's capabilities.
3. Refused if a transaction is open (rule 9); the token is opened for this call only.
4. Idempotency reservation (unit) when the context has a key; a repeat returns the stored outcome.
5. Provider call (no unit): zone looked up with the connection's token, then the write; "already exists / gone"
   mapped after an exact lookup.
6. Unit: lock the connection row, update the snapshot row (0.2.0: `local_written_at`, version), write the write-log
   row (`CONFLICT_002` when it cannot commit).
7. Event + audit entry (TXT hashed), then a debounced follow-up refresh request (0.2.0). Return the result (never the
   token).

## Flow of a refresh (0.2.0)

Lease (tiny unit) → paced fetch, no transaction → per zone: apply (unit checking the lease), records in batches of
500, sweep → tombstone unseen zones → finish or fail → event (and audit for a failure) → resend a request made during
the run ([CONCURRENCY.md](CONCURRENCY.md#refresh-run-020)).

## Persistence

Two tables (`<prefix>dns_connection`, `<prefix>dns_write_log`), plus three with `snapshot.enabled`
(`<prefix>dns_zone_snapshot`, `<prefix>dns_record_snapshot`, `<prefix>dns_refresh_state`), written through DBAL only,
mapped read-only with XML (default) or attributes for schema tools; binary NO PAD key columns on MySQL / MariaDB ([INSTALLATION.md](INSTALLATION.md)).

## Host kinds

| Topic | Standard host | DDD / hexagonal host |
| --- | --- | --- |
| Tenancy | single tenant `default`, role checker | host resolver, checker and gate |
| Storage | default entity manager, attribute or XML mapping | own connection by `doctrine.entity_manager`, XML |
| Flush | never (DBAL units) | same |
| Secrets | sodium with env keys | DoctrineEncrypt bridge or own box |
| Events | Symfony dispatcher after the unit | same; the host maps them to its bus |

Both kinds run in the test suite (`tests/Integration/Kernel/BundleWiringTest.php`: standard = attribute mapping and
default ports; DDD = a second connection, XML mapping, table prefix `host_`, host checker, gate and settings provider).

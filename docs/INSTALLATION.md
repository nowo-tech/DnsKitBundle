# Installation

## Table of contents

- [Require the package](#require-the-package)
- [Register the bundle](#register-the-bundle)
- [Flex recipe](#flex-recipe)
- [Root key](#root-key)
- [Supported databases](#supported-databases)
- [Create the tables](#create-the-tables)
  - [Reference DDL](#reference-ddl)
  - [Snapshot tables (0.2.0, `snapshot.enabled: true`)](#snapshot-tables-020-snapshotenabled-true)
- [Optional packages](#optional-packages)
- [First connection](#first-connection)

## Require the package

```bash
composer require nowo-tech/dns-kit-bundle
# optional
composer require symfony/security-bundle nowo-tech/doctrine-encrypt-bundle nowo-tech/audit-kit-bundle
```

## Register the bundle

Flex does it; otherwise add to `config/bundles.php`:

```php
Nowo\DnsKitBundle\NowoDnsKitBundle::class => ['all' => true],
```

DoctrineBundle and FrameworkBundle must be registered (the kit prepends its read-only mapping on the configured entity
manager).

## Flex recipe

`.symfony/recipe/nowo-tech/dns-kit-bundle/0.1` writes `config/packages/nowo_dns_kit.yaml` (keys from the environment,
every permission list empty: nobody until you map roles) and adds `NOWO_DNS_KIT_KEYS` / `NOWO_DNS_KIT_CURRENT_KEY_ID`
to `.env` with empty values.

## Root key

```bash
php -r 'echo json_encode(["k2026" => base64_encode(random_bytes(32))]), PHP_EOL;'
```

Put the output in `NOWO_DNS_KIT_KEYS` (your secret store, `.env.local`, never a committed file) and `k2026` in
`NOWO_DNS_KIT_CURRENT_KEY_ID`. Without a key the container build fails ([CONFIGURATION.md](CONFIGURATION.md#secrets)).

## Supported databases

MySQL 8.4, MariaDB 11.4, PostgreSQL 16+ (CI: 17) and SQLite, on DBAL 3.8+ and 4. On MySQL / MariaDB the exact-key
columns (`id`, `tenant_id`, `provider`, `label_key`, `token_key_id`, statuses, provider ids, `idempotency_key`,
`request_hash`, actors) get the binary NO PAD collation (`utf8mb4_0900_bin` / `utf8mb4_nopad_bin`) through the kit's
mapping listener, so `ORG-1` never matches `org-1` or `ORG-1 ` (REQ-SEC-006).

## Create the tables

The kit ships no migrations (house pattern: the tables are mapped read-only, so your own migrations tool owns them
on MySQL, MariaDB, PostgreSQL and SQLite alike). Your usual tool sees them:

```bash
bin/console doctrine:migrations:diff      # Doctrine Migrations
# or, in development
bin/console doctrine:schema:update --force
bin/console nowo:dns-kit:schema-check     # exit 0 when every table and column is in place
```

The prefix is `doctrine.table_prefix` (default `nowo_`).

### Reference DDL

SQLite / generic form with the default prefix (`TestDatabase` + `SchemaTool`; MySQL / MariaDB add the binary
collations above, PostgreSQL uses `TIMESTAMP(0) WITHOUT TIME ZONE`, `TEXT` and `JSON`):

```sql
CREATE TABLE nowo_dns_connection (id VARCHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL, provider VARCHAR(32) NOT NULL,
  label VARCHAR(80) NOT NULL, label_key VARCHAR(80) NOT NULL, slot SMALLINT NOT NULL, token_sealed CLOB NOT NULL,
  token_key_id VARCHAR(16) NOT NULL, token_last4 VARCHAR(4) NOT NULL, provider_token_id VARCHAR(64) DEFAULT NULL,
  token_status VARCHAR(16) NOT NULL, token_expires_on DATETIME DEFAULT NULL, scopes CLOB NOT NULL, accounts CLOB NOT NULL,
  checked_at DATETIME DEFAULT NULL, status VARCHAR(16) NOT NULL, created_by VARCHAR(128) DEFAULT NULL,
  created_at DATETIME NOT NULL, updated_by VARCHAR(128) DEFAULT NULL, updated_at DATETIME NOT NULL, version INTEGER NOT NULL,
  PRIMARY KEY (id));
CREATE INDEX nowo_dns_connection_tenant_status ON nowo_dns_connection (tenant_id, status);
CREATE UNIQUE INDEX nowo_dns_connection_tenant_label ON nowo_dns_connection (tenant_id, label_key);
CREATE UNIQUE INDEX nowo_dns_connection_tenant_slot ON nowo_dns_connection (tenant_id, slot);

CREATE TABLE nowo_dns_write_log (id VARCHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL, connection_id VARCHAR(36) NOT NULL,
  "action" VARCHAR(32) NOT NULL, provider_zone_id VARCHAR(64) DEFAULT NULL, provider_record_id VARCHAR(64) DEFAULT NULL,
  record_type VARCHAR(8) DEFAULT NULL, idempotency_key VARCHAR(64) DEFAULT NULL, request_hash VARCHAR(64) DEFAULT NULL,
  outcome VARCHAR(16) NOT NULL, error_code VARCHAR(16) DEFAULT NULL, flag VARCHAR(16) DEFAULT NULL,
  actor_id VARCHAR(128) DEFAULT NULL, occurred_at DATETIME NOT NULL, PRIMARY KEY (id));
CREATE INDEX nowo_dns_write_log_connection_time ON nowo_dns_write_log (connection_id, occurred_at);
CREATE UNIQUE INDEX nowo_dns_write_log_tenant_key ON nowo_dns_write_log (tenant_id, idempotency_key);
```

No foreign key to host tables; the write log has no foreign key to the connection (it outlives a removed connection:
ids and codes only).

### Snapshot tables (0.2.0, `snapshot.enabled: true`)

Mapped only when the snapshot is enabled (mapping `NowoDnsKitBundleSnapshot`), so hosts that do not use it get no new
table. Same platform notes as above (binary NO PAD key columns on MySQL / MariaDB; `BOOLEAN` is `TINYINT(1)` there
and `BOOLEAN` on PostgreSQL):

```sql
CREATE TABLE nowo_dns_zone_snapshot (id VARCHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL, connection_id VARCHAR(36) NOT NULL,
  provider_zone_id VARCHAR(64) NOT NULL, name VARCHAR(253) NOT NULL, name_key VARCHAR(253) NOT NULL, status VARCHAR(16) NOT NULL,
  paused BOOLEAN NOT NULL, zone_type VARCHAR(16) NOT NULL, plan_name VARCHAR(64) DEFAULT NULL, name_servers CLOB NOT NULL,
  original_name_servers CLOB NOT NULL, original_registrar VARCHAR(128) DEFAULT NULL, account_id VARCHAR(64) NOT NULL,
  account_name VARCHAR(128) DEFAULT NULL, ssl_mode VARCHAR(16) DEFAULT NULL, registrar_expires_on DATETIME DEFAULT NULL,
  gaps CLOB NOT NULL, record_count INTEGER NOT NULL, provider_created_on DATETIME DEFAULT NULL,
  provider_modified_on DATETIME DEFAULT NULL, activated_on DATETIME DEFAULT NULL, local_written_at DATETIME DEFAULT NULL,
  seen_generation BIGINT NOT NULL, deleted_at DATETIME DEFAULT NULL, version INTEGER NOT NULL, PRIMARY KEY (id));
CREATE INDEX nowo_dns_zone_snapshot_tenant_name ON nowo_dns_zone_snapshot (tenant_id, name_key);
CREATE INDEX nowo_dns_zone_snapshot_tenant_status ON nowo_dns_zone_snapshot (tenant_id, status);
CREATE INDEX nowo_dns_zone_snapshot_tenant_expires ON nowo_dns_zone_snapshot (tenant_id, registrar_expires_on);
CREATE INDEX nowo_dns_zone_snapshot_deleted ON nowo_dns_zone_snapshot (deleted_at);
CREATE UNIQUE INDEX nowo_dns_zone_snapshot_connection_zone ON nowo_dns_zone_snapshot (connection_id, provider_zone_id);

CREATE TABLE nowo_dns_record_snapshot (id VARCHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL, connection_id VARCHAR(36) NOT NULL,
  zone_snapshot_id VARCHAR(36) NOT NULL, provider_record_id VARCHAR(64) NOT NULL, record_type VARCHAR(8) NOT NULL,
  name VARCHAR(253) NOT NULL, name_key VARCHAR(253) NOT NULL, content CLOB NOT NULL, ttl INTEGER NOT NULL,
  proxied BOOLEAN DEFAULT NULL, proxiable BOOLEAN NOT NULL, priority INTEGER DEFAULT NULL, comment VARCHAR(100) DEFAULT NULL,
  provider_modified_on DATETIME DEFAULT NULL, local_written_at DATETIME DEFAULT NULL, seen_generation BIGINT NOT NULL,
  version INTEGER NOT NULL, PRIMARY KEY (id));
CREATE INDEX nowo_dns_record_snapshot_lookup ON nowo_dns_record_snapshot (tenant_id, zone_snapshot_id, record_type, name_key);
CREATE INDEX nowo_dns_record_snapshot_connection ON nowo_dns_record_snapshot (connection_id);
CREATE UNIQUE INDEX nowo_dns_record_snapshot_zone_record ON nowo_dns_record_snapshot (zone_snapshot_id, provider_record_id);

CREATE TABLE nowo_dns_refresh_state (connection_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(128) NOT NULL, status VARCHAR(16) NOT NULL,
  generation BIGINT NOT NULL, lease_until DATETIME DEFAULT NULL, lease_holder VARCHAR(36) DEFAULT NULL,
  last_attempt_at DATETIME DEFAULT NULL, last_success_at DATETIME DEFAULT NULL, last_error_code VARCHAR(16) DEFAULT NULL,
  last_error_at DATETIME DEFAULT NULL, last_error_detail CLOB DEFAULT NULL, requested_at DATETIME DEFAULT NULL,
  zone_count INTEGER NOT NULL, record_count INTEGER NOT NULL, version INTEGER NOT NULL, PRIMARY KEY (connection_id));
CREATE INDEX nowo_dns_refresh_state_tenant ON nowo_dns_refresh_state (tenant_id);
CREATE INDEX nowo_dns_refresh_state_lease ON nowo_dns_refresh_state (status, lease_until);
```

No foreign key: snapshot rows are deleted in chunks by the kit (connection removal, tombstone purge, tenant erase),
never by a cascade.

## Optional packages

| Package | Enables |
| --- | --- |
| `symfony/security-bundle` | role-based default checker, user actor resolver |
| `nowo-tech/doctrine-encrypt-bundle` ^2.15 | `secrets.box: doctrine_encrypt` |
| `nowo-tech/audit-kit-bundle` ^2.1 | audit entries in the AuditKit action log |
| `nowo-tech/instance-settings-bundle` ^1.25 | runtime settings from the database (`instance_settings.enabled`) |
| `phpunit/phpunit` | `DnsProviderContractTestCase` for your own adapters |
| `symfony/messenger` | background refresh (`RefreshDnsConnection`, 0.2.0) |
| `symfony/scheduler` + `dragonmantank/cron-expression` | the schedule `nowo_dns_kit` (`refresh.scheduler`, 0.2.0) |
| `nowo-tech/ui-kit-bundle` ^2.77 + `symfony/twig-bundle`, `symfony/form`, `symfony/security-csrf` | the pages (`ui.enabled`, 0.2.0) |

## First connection

Create a Cloudflare API token ([CLOUDFLARE.md](CLOUDFLARE.md)), then:

```bash
bin/console nowo:dns-kit:connection:add "Main Cloudflare" --tenant=acme --actor=ops   # hidden prompt
bin/console nowo:dns-kit:connection:list --tenant=acme
bin/console nowo:dns-kit:zones:list <connection id> --tenant=acme
```

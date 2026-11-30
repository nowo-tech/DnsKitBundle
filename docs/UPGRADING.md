# Upgrading

## Table of contents

- [To 0.1.0](#to-010)

## To 0.1.0

First release. Nothing to migrate:

1. `composer require nowo-tech/dns-kit-bundle`.
2. Generate the sodium root key into `NOWO_DNS_KIT_KEYS` / `NOWO_DNS_KIT_CURRENT_KEY_ID` (or set
   `secrets.box: doctrine_encrypt`).
3. Create the tables `nowo_dns_connection` and `nowo_dns_write_log` ([INSTALLATION.md](INSTALLATION.md)).
4. Map the roles (`security.*_roles`) or alias your own access checker, tenant gate and resolvers.

Deprecations: none (no direct deprecation in CI, REQ-SF-005).

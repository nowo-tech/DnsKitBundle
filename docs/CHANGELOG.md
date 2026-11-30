# Changelog

All notable changes to this project are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project adheres to
[Semantic Versioning](https://semver.org/).

## Table of contents

- [[Unreleased]](#unreleased)
- [[0.1.0] - 2026-11-30](#010---2026-11-30)

## [Unreleased]

### Changed

- Demo: Symfony 8.2.


## [0.1.0] - 2026-11-30

Target 0.1.0 (contract v0.1, slice S1, Q-DNS-1..14 as recommended; immediate security audit before the tag).

### Added

- Provider port `DnsProviderInterface` with `ProviderCapabilities`, and the conformance suite
  `Nowo\DnsKitBundle\Testing\DnsProviderContractTestCase` for later providers.
- Cloudflare adapter: constant base URL `https://api.cloudflare.com/client/v4/`, OutboundUrlGuard (private addresses
  never allowed, public IP pinned), no redirects, idle timeout and total duration cap, response size cap, 429 / 5xx
  backoff in the console only, env-only kill switch `outbound.enabled`.
- Token check with scope probes (Q-DNS-7: unproven scopes are `Unknown`) and the optional SSL-mode and
  registrar-expiry enrichments (Q-DNS-8: a missing scope is a gap).
- Account list, zone and record CRUD (A, AAAA, CNAME, TXT, MX, CAA, SRV), typed-name zone delete (Q-DNS-3),
  idempotent writes: idempotency key reserved before the call, "already exists / already gone" mappings (Q-DNS-11).
- Tenant connections (label + token) sealed through `DnsSecretBoxInterface`: sodium default with env-only keys, a
  DoctrineEncrypt bridge, rotation (`nowo:dns-kit:secrets:rotate`); global API keys refused; only the last four
  characters readable; no env fallback.
- Post-commit events (ids, action, values with TXT `sha256:`-hashed, Q-DNS-6) and audit entries (PSR-3 sink, AuditKit
  bridge).
- Host ports: access checker (deny by default, role-based default), tenant gate, tenant and actor resolvers, audit sink,
  settings provider (REQ-RUNTIME-004) with the settings table and an Instance Settings bridge.
- DBAL storage (`nowo_dns_connection`, `nowo_dns_write_log`) inside transaction-doctrine write units; no provider call
  inside a transaction (refused); per-tenant slot cap; `CONFLICT_001` / `CONFLICT_002`.
- Console: `nowo:dns-kit:connection:{add,check,list,remove}`, `nowo:dns-kit:zones:list`,
  `nowo:dns-kit:secrets:rotate`, `nowo:dns-kit:schema-check`.
- Demo (Symfony 8.1, FrankenPHP worker, fake Cloudflare API), Flex recipe, 10 locales.
- Immediate security audit ZFN folded in: the idempotency takeover window follows the settings and a taken-over
  write answers `CONFLICT_002` without events (L1); status, scope and check updates bump the version (L2);
  `zone_delete.require_no_records` fails closed and counts records of every type (L3); relabel and remove refuse an
  open transaction (L4); `outbound.backoff` (`auto` / `always` / `never`); the default checker reads the token's role
  names; literal `secrets.keys` refused in `prod`; canary extended to the console and the DoctrineEncrypt box.

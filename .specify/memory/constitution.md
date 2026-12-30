# DnsKitBundle Constitution

## Core Principles

### I. Documented integrator contract
Product behaviour lives in `docs/CONTRACT.md` (contract v0.1: owner answers Q-DNS-1 … 14 of 2026-12-02 in
`docs/QUESTIONS.md`, the host application cross-check, plus the 0.1.0 deviations of section 24), `specs/001-baseline/spec.md`,
`docs/SPEC-DRIVEN-DEVELOPMENT.md` and the integrator docs (`USAGE.md`, `CONFIGURATION.md`, `CLOUDFLARE.md`). The code is the reference for
0.1.0; demos are illustrative unless promoted in the spec.

### II. Spec-first, test-proven
PHPUnit, PHPStan (level max, FrankenPHP rulesets) and Deptrac are the mechanical proof. Behavioural changes require
tests; the coverage of `src/` (including `src/Testing`) stays at 100 %.

### III. 100% code inventory traceability
Every production file under `src/` appears in `specs/001-baseline/code-inventory.md` with a semantic requirement id.
New, moved or removed files update the inventory in the same pull request.

### IV. Cursor + Spec Kit
GitHub Spec Kit is initialized with **Cursor Agent** (`cursor-agent`, scripts `sh`). Skills live in
`.cursor/skills/speckit-*`.

### V. Symfony compatibility
Follow the PHP (`>=8.2 <8.7`) and Symfony (`^7.4 || ^8.0`) ranges of `composer.json` and the README badges.

### VI. Standard by default, DDD opt-in
Works out of the box in a standard Symfony project (role-based checker, single tenant, security actor, sodium box);
usable from a strict DDD / hexagonal host (own checker, gate, resolvers, secret box, settings provider, XML mapping,
separate entity manager). Public contracts are interfaces and value objects without Symfony, Doctrine or HTTP types;
layers are checked by Deptrac. Both host kinds are tested.

### VII. Tokens sealed, tenants isolated, calls contained
Tokens are checked before they are stored, sealed with AEAD bound to tenant and connection, never logged, returned or
dumped (only the last four characters are shown), and keys come from the environment only. Every lookup is
`(tenant, id)` with an exact re-check; a foreign id is "not found". Provider calls go only to the constant Cloudflare
base URL through OutboundUrlGuard, without redirects, never inside a transaction. The bundle never persists, flushes,
clears or resets an entity manager (DBAL write units). Access is denied by default; messages and logs never carry a
token or a provider message.

### VIII. Worker-safe
FrankenPHP worker mode with the kernel kept alive and not reset: no request, user, tenant or token state in services
and no memo; a 500-call worker test alternating two tenants proves flat memory and no leak between them.

## Governance
Amendments update this file, the baseline spec when principles affect behavior, and `docs/CHANGELOG.md` when
consumer-visible.

**Version**: 1.0.0 | **Ratified**: 2026-12-02 | **Last Amended**: 2026-12-02

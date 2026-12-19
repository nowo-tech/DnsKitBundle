# Cloudflare tokens and scopes

Endpoints, fields and paging limits were verified in 0.3.1 against the Cloudflare API v4 OpenAPI schema
([cloudflare/api-schemas](https://github.com/cloudflare/api-schemas), `openapi.json`) and the API docs
([API reference](https://developers.cloudflare.com/api/),
[DNS record types](https://developers.cloudflare.com/dns/manage-dns-records/reference/dns-record-types/)); the
adapter is tested against a fake API and against realistic v4 answers (`tests/Fixtures/Cloudflare`). Error codes
beyond those the schema shows stay **to verify** (contract risk R1).

## Table of contents

- [Create a token](#create-a-token)
- [What each permission enables](#what-each-permission-enables)
- [How the kit checks a token](#how-the-kit-checks-a-token)
- [Account-owned and user tokens](#account-owned-and-user-tokens)
- [What a refresh reads and skips (0.3.1)](#what-a-refresh-reads-and-skips-031)
- [Error codes](#error-codes)

## Create a token

In the Cloudflare dashboard: *My Profile → API Tokens → Create Token → Custom token*. Never use the **Global API Key**
(37 hex characters): the kit refuses it before any call.

| Use | Permissions | Resources |
| --- | --- | --- |
| Read zones and records (minimum) | Zone · Zone · Read; Zone · DNS · Read | Include · All zones of the account (or specific zones) |
| Change records | + Zone · DNS · Edit | same |
| Create / delete zones | + Zone · Zone · Edit; Account · Account Settings · Read (to list accounts) | Include · the account |
| SSL mode enrichment (optional) | + Zone · Zone Settings · Read | same |
| Registrar expiry enrichment (optional) | + Account · Registrar · Read | the account |

## What each permission enables

| `DnsScope` | Cloudflare permission | Kit feature |
| --- | --- | --- |
| `zone_read` | Zone Read | list / find zones |
| `zone_edit` | Zone Edit | create / delete zones |
| `dns_read` | DNS Read | list / find records |
| `dns_edit` | DNS Edit | create / update / delete records |
| `zone_settings_read` | Zone Settings Read | `ZoneDetails::$sslMode` (else a `scope_missing` gap) |
| `registrar_read` | Registrar Read | `ZoneDetails::$registrarExpiresOn` (else a gap) |
| `account_read` | Account Settings Read | `listAccounts()`; picking the account of a new zone |

## How the kit checks a token

`verifyToken()` (Q-DNS-7):

1. `GET user/tokens/verify` (user tokens); when Cloudflare refuses it there, `GET accounts/{id}/tokens/verify` for up
   to five accounts the token can list (account-owned tokens). Nothing accepted: `Invalid`.
2. Only an `active` token is stored (`disabled` / `expired` / `Invalid` answer `DNS_004`).
3. Read probes with `per_page=5`: zones, the first zone's records and SSL setting, the first account's registrar
   registrations (`GET accounts/{id}/registrar/registrations`). A probe that succeeds proves `Present`, a 403 proves
   `Missing`, anything else stays `Unknown`. An **empty** `GET accounts` answer proves nothing: `account_read` stays
   `Unknown`.
4. `zone_edit` / `dns_edit` come from the first zone's `permissions` list when Cloudflare sends it (`#zone:edit`,
   `#dns_records:edit`; the schema marks this list as legacy and deprecated); otherwise they stay `Unknown`. A 403 on
   a later write flips the scope to `Missing`.

A scope that cannot be proven is **never** `Present`.

## Account-owned and user tokens

Both work. A user token verifies at `user/tokens/verify`; an account-owned token at
`accounts/{account id}/tokens/verify`, which the kit reaches through the account list. When `GET accounts` lists
nothing (a token with only zone-level permissions, for example "All zones from all accounts" with Zone and DNS
permissions, answers an empty list) the kit uses the accounts of the zones it sees (`account{id,name}` of
`GET zones`) for that verification and for the registrar probe (0.3.1). The connection's account list stays what
`GET accounts` returned. A refresh never needs it: zones are listed with `GET zones` over every zone the token sees.

## What a refresh reads and skips (0.3.1)

- **Zones** (`GET zones`, `per_page=50`, `result_info.page` / `total_pages`): `id`, `name`, `status`, `paused`,
  `type`, `account`, `plan.name`, `name_servers`, `original_name_servers`, `original_registrar` and the three dates;
  every other field (`owner`, `meta`, `tenant`, `tenant_unit`, `vanity_name_servers`, `original_dnshost`,
  `permissions`, ...) is ignored. A zone object the kit cannot read is skipped (`zone_malformed`).
- **Records** (`GET zones/{id}/dns_records`, `per_page=100`): A, AAAA, CNAME, TXT, MX (`priority`), CAA (`data`) and
  SRV (`data`) are kept; TXT content arrives as quoted character strings (split at 255 bytes) and is joined back.
  Every other type (NS, PTR, HTTPS, SVCB, TLSA, URI, LOC, CERT, DS, DNSKEY, NAPTR, SSHFP, SMIMEA, OPENPGPKEY, ...) is
  skipped and counted (`record_type_unsupported`, "skipped N records of type X"). A record of a kept type whose
  values the kit refuses (for example a null MX `.`, a CAA tag other than issue / issuewild / iodef, a TXT over 2048
  characters) is skipped with `record_malformed` and the static reason (`content_invalid`, `record_name_invalid`,
  `ttl_out_of_range`, `priority_out_of_range`, `id_invalid`).
- **SSL mode** (`GET zones/{id}/settings/ssl`) and **registrar expiry**
  (`GET accounts/{account}/registrar/registrations/{domain}`, `expires_at`) are optional: a 403, or a refusal with an
  authentication code (9109, 10000), is a `scope_missing` gap plus `section_unavailable` (reason `permission`); a
  missing route, a domain not registered at Cloudflare or a per-setting error is a `not_available` gap.
- **Still fatal**: a broken envelope (`DNS_009`, reason `envelope_invalid`), a body over
  `outbound.max_response_bytes` (`body_too_large`), an unmapped refusal of a required call (`provider_refused`), an
  authentication failure (`DNS_004`), a missing permission on zones or records (`DNS_005`), rate limits and outages.

The warnings (`SnapshotWarning`: `code`, `count`, `recordType`, `section`, `reason`; never content or names) are kept
with each zone (`ZoneSnapshotView::$warnings`), merged into `RefreshReport::$warnings` and
`DnsSnapshotRefreshed::$warnings`, and logged (`DNS kit refresh skipped provider objects.`, codes and counts only).
A failed run logs and stores the exception class (0.3.2: an anonymous class without its file path) and the static
reason next to the code and phase.

**Skipped objects are not shown (ZMY-I4).** A zone or a record the run skips is not in the local mirror: a zone that
was stored before is soft-deleted like a zone that is gone (and comes back on the first run that reads it cleanly), a
record that was stored before is removed. Pages and readers therefore show fewer zones or records than the Cloudflare
dashboard; the warning on the zone (or on the run, for a skipped zone) says how many and why. Writes are not affected:
they go to Cloudflare and stay strict. A change only in the skipped counts does not count as a zone change (0.3.2:
no version bump, the warnings are still updated).

## Error codes

`CloudflareErrorMapper` (the schema shows 7003 "No route for the URI" and 10000 for a registrar domain that is not
found; the others stay to verify): HTTP 401 or codes 1000 / 6003 / 6111 / 9106 / 9109 / 10000 → `DNS_004`;
403 → `DNS_005`; 404 or 1001 / 7000 / 7003 / 81044 → `DNS_002`; 1061 / 81053 / 81057 / 81058 → `DNS_007`; 429 →
`DNS_006`; 5xx → `DNS_008`; other 4xx → `DNS_001` (`provider_refused`, codes kept); anything else → `DNS_009`.
Cloudflare's message strings are never read.

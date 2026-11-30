# Cloudflare tokens and scopes

Everything about the Cloudflare API in this bundle (endpoints, fields, codes, limits) is **to verify against the
Cloudflare docs** (contract risk R1): the adapter is tested against a fake API built from the same assumptions.

## Table of contents

- [Create a token](#create-a-token)
- [What each permission enables](#what-each-permission-enables)
- [How the kit checks a token](#how-the-kit-checks-a-token)
- [Account-owned and user tokens](#account-owned-and-user-tokens)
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
   domains. A probe that succeeds proves `Present`, a 403 proves `Missing`, anything else stays `Unknown`.
4. `zone_edit` / `dns_edit` come from the first zone's `permissions` list when Cloudflare sends it (`#zone:edit`,
   `#dns_records:edit`); otherwise they stay `Unknown`. A 403 on a later write flips the scope to `Missing`.

A scope that cannot be proven is **never** `Present`.

## Account-owned and user tokens

Both work. A user token verifies at `user/tokens/verify`; an account-owned token at
`accounts/{account id}/tokens/verify`, which the kit reaches through the account list (the token needs Account
Settings Read to be found that way).

## Error codes

`CloudflareErrorMapper` (codes to verify): HTTP 401 or codes 1000 / 6003 / 6111 / 9106 / 9109 / 10000 → `DNS_004`;
403 → `DNS_005`; 404 or 1001 / 7000 / 7003 / 81044 → `DNS_002`; 1061 / 81053 / 81057 / 81058 → `DNS_007`; 429 →
`DNS_006`; 5xx → `DNS_008`; other 4xx → `DNS_001` (`provider_refused`, codes kept); anything else → `DNS_009`.
Cloudflare's message strings are never read.

<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Cloudflare;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Domain\Dto\CreatedZone;
use Nowo\DnsKitBundle\Domain\Dto\DnsRecord;
use Nowo\DnsKitBundle\Domain\Dto\Page;
use Nowo\DnsKitBundle\Domain\Dto\ProviderAccount;
use Nowo\DnsKitBundle\Domain\Dto\ProviderCapabilities;
use Nowo\DnsKitBundle\Domain\Dto\RecordInput;
use Nowo\DnsKitBundle\Domain\Dto\RecordPatch;
use Nowo\DnsKitBundle\Domain\Dto\SnapshotWarning;
use Nowo\DnsKitBundle\Domain\Dto\TokenCheck;
use Nowo\DnsKitBundle\Domain\Dto\Zone;
use Nowo\DnsKitBundle\Domain\Dto\ZoneDetails;
use Nowo\DnsKitBundle\Domain\Enum\DnsScope;
use Nowo\DnsKitBundle\Domain\Enum\EnrichmentGap;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Enum\ScopeState;
use Nowo\DnsKitBundle\Domain\Enum\TokenStatus;
use Nowo\DnsKitBundle\Domain\Exception\DnsAuthenticationException;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;
use Nowo\DnsKitBundle\Domain\Exception\DnsProviderResponseException;
use Nowo\DnsKitBundle\Domain\Exception\DnsRateLimitedException;
use Nowo\DnsKitBundle\Domain\Exception\DnsScopeMissingException;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use Nowo\DnsKitBundle\Domain\Port\DnsProviderInterface;
use Nowo\DnsKitBundle\Domain\Value\DnsApiToken;
use Nowo\DnsKitBundle\Domain\Value\ProviderAccountId;
use Nowo\DnsKitBundle\Domain\Value\ProviderKey;
use Nowo\DnsKitBundle\Domain\Value\ProviderRecordId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\RecordName;
use Nowo\DnsKitBundle\Domain\Value\ZoneName;
use Psr\Clock\ClockInterface;
use SensitiveParameter;

use function array_is_list;
use function array_slice;
use function array_values;
use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function preg_match;

/**
 * The Cloudflare adapter of {@see DnsProviderInterface} (contract section 7.2). Endpoints, paging limits and fields
 * verified in 0.3.1 against the Cloudflare API v4 OpenAPI schema (https://github.com/cloudflare/api-schemas) and
 * https://developers.cloudflare.com/api/ (see {@see CloudflareMapper} for the fields). Listings are tolerant: a
 * record of a type the kit does not manage, or an object it cannot read, is skipped and counted in the page's
 * warnings; the optional enrichments (SSL mode, registrar expiry) degrade to a gap when the token may not read them.
 * A broken envelope, an authentication failure on a required call or an oversized body still fail. Paths are built
 * only from validated ids (32 lower-case hex, checked before any call: anything else is "not found" without a
 * request); query strings go through the HTTP client's encoder;
 * pagination is bounded ({@see self::MAX_PAGES}) and only the integers `page` / `total_pages` are read, never a URL
 * from a body. Stateless (worker mode): the token lives in the call's arguments only.
 */
final readonly class CloudflareDnsProvider implements DnsProviderInterface
{
    /** Most pages one listing walks. */
    public const MAX_PAGES = 200;

    /** Zones per page (the API's maximum, `per_page` 5..50). */
    public const ZONES_PER_PAGE = 50;

    /** Records per page (the API's default; it accepts up to 5,000,000, a page stays small). */
    public const RECORDS_PER_PAGE = 100;

    /** Lowest explicit TTL (`dns-records_ttl`: 60, 30 on Enterprise zones; 1 is automatic). */
    public const MIN_TTL = 60;

    /** Accounts checked for an account-owned token. */
    private const MAX_ACCOUNT_TOKEN_CHECKS = 5;

    /** Most accounts kept. */
    private const MAX_ACCOUNTS = 50;

    /** Legacy zone `permissions` strings that prove the write scopes (deprecated by Cloudflare: often absent). */
    private const ZONE_EDIT = '#zone:edit';

    /** Legacy DNS write permission string. */
    private const DNS_EDIT = '#dns_records:edit';

    /**
     * Wires the client.
     */
    public function __construct(private CloudflareClient $client, private ClockInterface $clock)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function key(): ProviderKey
    {
        return new ProviderKey(ProviderKey::CLOUDFLARE);
    }

    /**
     * {@inheritDoc}
     */
    public function capabilities(): ProviderCapabilities
    {
        return new ProviderCapabilities(true, self::MIN_TTL, RecordType::cases(), self::ZONES_PER_PAGE, self::RECORDS_PER_PAGE);
    }

    /**
     * {@inheritDoc}
     *
     * `GET user/tokens/verify` (user tokens), else `GET accounts/{id}/tokens/verify` for the accounts the token sees
     * (account-owned tokens); then read probes with `per_page=5` and the zones' `permissions` (Q-DNS-7). When
     * `GET accounts` lists nothing (a token without an account-level permission answers an empty list) or cannot be
     * read, `account_read` stays Unknown (Missing on a 403) and the accounts of the zones the token sees
     * (`account{id,name}` of `GET zones`) stand in for the account-token verification and the registrar probe; the
     * check's own account list stays what `GET accounts` listed (zone creation keeps its rules). Nothing else depends
     * on accounts: zones are listed without an account filter.
     */
    public function verifyToken(#[SensitiveParameter] DnsApiToken $token): TokenCheck
    {
        $now    = $this->clock->now();
        $result = $this->verifyResult($token, 'user/tokens/verify');
        $scopes = TokenCheck::unknownScopes();
        try {
            $accounts                             = $this->listAccounts($token);
            $scopes[DnsScope::AccountRead->value] = $accounts === [] ? ScopeState::Unknown : ScopeState::Present;
        } catch (DnsScopeMissingException|DnsAuthenticationException) {
            $accounts                             = [];
            $scopes[DnsScope::AccountRead->value] = ScopeState::Missing;
        } catch (DnsProviderResponseException|DnsNotFoundException|DnsValidationException) {
            $accounts = [];
        }
        $reach = $accounts !== [] ? $accounts : $this->zoneAccounts($token);
        if ($result === null) {
            foreach (array_slice($reach, 0, self::MAX_ACCOUNT_TOKEN_CHECKS) as $account) {
                $result = $this->verifyResult($token, 'accounts/' . $this->path($account->id->value) . '/tokens/verify');
                if ($result !== null) {
                    break;
                }
            }
        }
        if ($result === null) {
            return TokenCheck::invalid($now);
        }

        $status = TokenStatus::tryFrom(is_string($result['status'] ?? null) ? $result['status'] : '') ?? TokenStatus::Invalid;
        $id     = is_string($result['id'] ?? null) && CloudflareMapper::isId($result['id']) ? $result['id'] : null;
        $check  = new TokenCheck($status, $id, CloudflareMapper::date($result['expires_on'] ?? null), CloudflareMapper::date($result['not_before'] ?? null), $scopes, $accounts, $now);
        if ($status !== TokenStatus::Active) {
            return $check;
        }

        return new TokenCheck($status, $id, $check->expiresOn, $check->notBefore, $this->probe($token, $reach, $scopes), $accounts, $now);
    }

    /**
     * {@inheritDoc}
     */
    public function listAccounts(#[SensitiveParameter] DnsApiToken $token): array
    {
        $accounts = [];
        for ($page = 1; $page <= self::MAX_PAGES; ++$page) {
            $answer = $this->client->call($token, 'GET', 'accounts', ['page' => $page, 'per_page' => self::MAX_ACCOUNTS]);
            foreach ($this->rows($answer->result) as $row) {
                try {
                    $accounts[] = CloudflareMapper::account($row);
                } catch (DnsKitException) {
                    // An account object the kit cannot read is left out (0.3.1).
                }
            }
            $pages = CloudflareMapper::pages($answer->info);
            if ($pages === null || $pages[0] >= $pages[1] || count($accounts) >= self::MAX_ACCOUNTS) {
                break;
            }
        }

        return array_slice($accounts, 0, self::MAX_ACCOUNTS);
    }

    /**
     * {@inheritDoc}
     */
    public function listZones(#[SensitiveParameter] DnsApiToken $token, ?string $cursor = null, ?ZoneName $name = null): Page
    {
        $page  = $this->page($cursor);
        $query = ['page' => $page, 'per_page' => self::ZONES_PER_PAGE];
        if ($name instanceof ZoneName) {
            $query['name'] = $name->value;
        }
        $answer   = $this->client->call($token, 'GET', 'zones', $query);
        $zones    = [];
        $warnings = [];
        foreach ($this->rows($answer->result) as $row) {
            $zone = CloudflareMapper::listedZone($row);
            if ($zone instanceof Zone) {
                $zones[] = $zone;
            } else {
                $warnings[] = $zone;
            }
        }

        return new Page($zones, $this->next($page, $answer), null, SnapshotWarning::merge($warnings));
    }

    /**
     * {@inheritDoc}
     *
     * `GET zones/{id}/settings/ssl` and `GET accounts/{account}/registrar/registrations/{domain}` (`expires_at`; the
     * older `registrar/domains` route is not in the API schema any more). Both are optional: a refusal for lack of
     * permission (403, or a refusal with an authentication code such as 9109 / 10000) is a `scope_missing` gap plus a
     * `section_unavailable` warning (reason `permission`); a missing route, a domain not registered at Cloudflare, a
     * per-setting error or an unreadable answer is a `not_available` gap. Only a rate limit or an unavailable
     * provider fails the zone.
     */
    public function zoneDetails(#[SensitiveParameter] DnsApiToken $token, Zone $zone): ZoneDetails
    {
        $gaps = [];
        $ssl  = null;

        try {
            $ssl = CloudflareMapper::sslMode($this->client->call($token, 'GET', 'zones/' . $this->path($zone->id->value) . '/settings/ssl')->result);
        } catch (DnsScopeMissingException|DnsAuthenticationException) {
            $gaps[ZoneDetails::SSL_MODE] = EnrichmentGap::ScopeMissing;
        } catch (DnsNotFoundException|DnsValidationException|DnsProviderResponseException) {
            $gaps[ZoneDetails::SSL_MODE] = EnrichmentGap::NotAvailable;
        }

        $expires = null;

        try {
            $result  = $this->client->call($token, 'GET', 'accounts/' . $this->path($zone->accountId->value) . '/registrar/registrations/' . $zone->name->value)->result;
            $expires = CloudflareMapper::date(is_array($result) ? ($result['expires_at'] ?? null) : null);
            if (!$expires instanceof DateTimeImmutable) {
                $gaps[ZoneDetails::REGISTRAR_EXPIRES_ON] = EnrichmentGap::NotAvailable;
            }
        } catch (DnsScopeMissingException|DnsAuthenticationException) {
            $gaps[ZoneDetails::REGISTRAR_EXPIRES_ON] = EnrichmentGap::ScopeMissing;
        } catch (DnsNotFoundException|DnsValidationException|DnsProviderResponseException) {
            $gaps[ZoneDetails::REGISTRAR_EXPIRES_ON] = EnrichmentGap::NotAvailable;
        }

        $warnings = [];
        foreach ($gaps as $section => $gap) {
            if ($gap === EnrichmentGap::ScopeMissing) {
                $warnings[] = new SnapshotWarning(SnapshotWarning::SECTION_UNAVAILABLE, 1, null, $section, SnapshotWarning::REASON_PERMISSION);
            }
        }

        return new ZoneDetails($zone, $ssl, $expires, $gaps, $warnings);
    }

    /**
     * {@inheritDoc}
     */
    public function listRecords(#[SensitiveParameter] DnsApiToken $token, ProviderZoneId $zone, ?string $cursor = null, ?RecordType $type = null): Page
    {
        $page  = $this->page($cursor);
        $query = ['page' => $page, 'per_page' => self::RECORDS_PER_PAGE];
        if ($type instanceof RecordType) {
            $query['type'] = $type->value;
        }
        $answer   = $this->client->call($token, 'GET', 'zones/' . $this->path($zone->value) . '/dns_records', $query);
        $rows     = $this->rows($answer->result);
        $records  = [];
        $warnings = [];
        foreach ($rows as $row) {
            $record = CloudflareMapper::listedRecord($row, $zone);
            if ($record instanceof DnsRecord) {
                $records[] = $record;
            } else {
                $warnings[] = $record;
            }
        }
        $total = $answer->info['total_count'] ?? null;

        return new Page($records, $this->next($page, $answer), is_int($total) ? $total : count($rows), SnapshotWarning::merge($warnings));
    }

    /**
     * {@inheritDoc}
     */
    public function createZone(#[SensitiveParameter] DnsApiToken $token, ProviderAccountId $account, ZoneName $name): CreatedZone
    {
        $this->path($account->value);
        $zone = CloudflareMapper::zone($this->client->call($token, 'POST', 'zones', [], ['name' => $name->value, 'account' => ['id' => $account->value], 'type' => 'full'])->result);

        return new CreatedZone($zone, $zone->nameServers);
    }

    /**
     * {@inheritDoc}
     */
    public function deleteZone(#[SensitiveParameter] DnsApiToken $token, ProviderZoneId $zone): void
    {
        $this->client->call($token, 'DELETE', 'zones/' . $this->path($zone->value));
    }

    /**
     * {@inheritDoc}
     */
    public function createRecord(#[SensitiveParameter] DnsApiToken $token, ProviderZoneId $zone, RecordInput $input): DnsRecord
    {
        return $this->record($this->client->call($token, 'POST', 'zones/' . $this->path($zone->value) . '/dns_records', [], CloudflareMapper::createPayload($input))->result, $zone);
    }

    /**
     * {@inheritDoc}
     */
    public function updateRecord(#[SensitiveParameter] DnsApiToken $token, ProviderZoneId $zone, ProviderRecordId $record, RecordPatch $patch): DnsRecord
    {
        $current = $this->findRecord($token, $zone, $record) ?? throw new DnsNotFoundException();

        return $this->record($this->client->call($token, 'PATCH', 'zones/' . $this->path($zone->value) . '/dns_records/' . $this->path($record->value), [], CloudflareMapper::patchPayload($patch, $current))->result, $zone);
    }

    /**
     * {@inheritDoc}
     */
    public function deleteRecord(#[SensitiveParameter] DnsApiToken $token, ProviderZoneId $zone, ProviderRecordId $record): void
    {
        $this->client->call($token, 'DELETE', 'zones/' . $this->path($zone->value) . '/dns_records/' . $this->path($record->value));
    }

    /**
     * {@inheritDoc}
     */
    public function findZoneByName(#[SensitiveParameter] DnsApiToken $token, ZoneName $name): ?Zone
    {
        foreach ($this->listZones($token, null, $name)->items as $zone) {
            if ($zone->name->value === $name->value) {
                return $zone;
            }
        }

        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function findRecords(#[SensitiveParameter] DnsApiToken $token, ProviderZoneId $zone, RecordType $type, RecordName $name): array
    {
        $answer  = $this->client->call($token, 'GET', 'zones/' . $this->path($zone->value) . '/dns_records', ['type' => $type->value, 'name' => $name->value, 'per_page' => self::RECORDS_PER_PAGE]);
        $records = [];
        foreach ($this->rows($answer->result) as $row) {
            $record = CloudflareMapper::record($row, $zone);
            if ($record instanceof DnsRecord && $record->type === $type && $record->name->value === $name->value) {
                $records[] = $record;
            }
        }

        return $records;
    }

    /**
     * {@inheritDoc}
     */
    public function findZone(#[SensitiveParameter] DnsApiToken $token, ProviderZoneId $zone): ?Zone
    {
        try {
            return CloudflareMapper::zone($this->client->call($token, 'GET', 'zones/' . $this->path($zone->value))->result);
        } catch (DnsNotFoundException) {
            return null;
        }
    }

    /**
     * {@inheritDoc}
     */
    public function findRecord(#[SensitiveParameter] DnsApiToken $token, ProviderZoneId $zone, ProviderRecordId $record): ?DnsRecord
    {
        try {
            return CloudflareMapper::record($this->client->call($token, 'GET', 'zones/' . $this->path($zone->value) . '/dns_records/' . $this->path($record->value))->result, $zone);
        } catch (DnsNotFoundException) {
            return null;
        }
    }

    /**
     * The `result` of a verify endpoint, or null when Cloudflare does not accept the token there.
     *
     * @throws DnsKitException a rate limit or an unavailable provider
     *
     * @return array<array-key, mixed>|null
     */
    private function verifyResult(#[SensitiveParameter] DnsApiToken $token, string $path): ?array
    {
        try {
            $result = $this->client->call($token, 'GET', $path)->result;
        } catch (DnsAuthenticationException|DnsScopeMissingException|DnsNotFoundException|DnsValidationException) {
            return null;
        }

        return is_array($result) ? $result : throw new DnsProviderResponseException();
    }

    /**
     * The accounts of the zones the token sees (first page of `GET zones`, distinct `account{id,name}`), for a token
     * whose `GET accounts` lists nothing; empty when the zones cannot be listed either.
     *
     * @throws DnsKitException a rate limit or an unavailable provider
     *
     * @return list<ProviderAccount>
     */
    private function zoneAccounts(#[SensitiveParameter] DnsApiToken $token): array
    {
        try {
            $rows = $this->rows($this->client->call($token, 'GET', 'zones', ['per_page' => self::ZONES_PER_PAGE])->result);
        } catch (DnsAuthenticationException|DnsScopeMissingException|DnsNotFoundException|DnsValidationException|DnsProviderResponseException) {
            return [];
        }
        $accounts = [];
        foreach ($rows as $row) {
            try {
                $account = CloudflareMapper::account(is_array($row) ? ($row['account'] ?? null) : null);
            } catch (DnsKitException) {
                continue;
            }
            $accounts[$account->id->value] ??= $account;
        }

        return array_slice(array_values($accounts), 0, self::MAX_ACCOUNTS);
    }

    /**
     * The read probes (Q-DNS-7): Present on success, Missing on a 403, Unknown when nothing can be probed; the write
     * scopes from the first zone's `permissions` when Cloudflare sends them.
     *
     * @param list<ProviderAccount> $accounts
     * @param array<string, ScopeState> $scopes
     *
     * @throws DnsKitException a rate limit or an unavailable provider
     *
     * @return array<string, ScopeState>
     */
    private function probe(#[SensitiveParameter] DnsApiToken $token, array $accounts, array $scopes): array
    {
        $zone                              = null;
        $scopes[DnsScope::ZoneRead->value] = $this->scope(function () use ($token, &$zone): void {
            $rows = $this->rows($this->client->call($token, 'GET', 'zones', ['per_page' => 5])->result);
            $zone = $rows[0] ?? null;
        });
        $zoneId = is_array($zone) && is_string($zone['id'] ?? null) && CloudflareMapper::isId($zone['id']) ? $zone['id'] : null;
        if ($zoneId !== null) {
            $scopes[DnsScope::DnsRead->value]          = $this->scope(fn (): CloudflareAnswer => $this->client->call($token, 'GET', 'zones/' . $zoneId . '/dns_records', ['per_page' => 5]));
            $scopes[DnsScope::ZoneSettingsRead->value] = $this->scope(fn (): CloudflareAnswer => $this->client->call($token, 'GET', 'zones/' . $zoneId . '/settings/ssl'));
            $permissions                               = is_array($zone) && is_array($zone['permissions'] ?? null) ? $zone['permissions'] : null;
            if ($permissions !== null) {
                $scopes[DnsScope::ZoneEdit->value] = in_array(self::ZONE_EDIT, $permissions, true) ? ScopeState::Present : ScopeState::Missing;
                $scopes[DnsScope::DnsEdit->value]  = in_array(self::DNS_EDIT, $permissions, true) ? ScopeState::Present : ScopeState::Missing;
            }
        }
        if ($accounts !== []) {
            $account                                = $this->path($accounts[0]->id->value);
            $scopes[DnsScope::RegistrarRead->value] = $this->scope(fn (): CloudflareAnswer => $this->client->call($token, 'GET', 'accounts/' . $account . '/registrar/registrations', ['per_page' => 5]));
        }

        return $scopes;
    }

    /**
     * The state a probe proves: Present when it succeeds, Missing on a 403, Unknown on any other refusal; a rate limit
     * or an unavailable provider fails the whole check.
     *
     * @param callable(): mixed $probe
     *
     * @throws DnsKitException
     */
    private function scope(callable $probe): ScopeState
    {
        try {
            $probe();

            return ScopeState::Present;
        } catch (DnsScopeMissingException) {
            return ScopeState::Missing;
        } catch (DnsRateLimitedException $e) {
            throw $e;
        } catch (DnsAuthenticationException|DnsNotFoundException|DnsValidationException|DnsProviderResponseException) {
            return ScopeState::Unknown;
        }
    }

    /**
     * A record from a write's result (a type the kit does not manage there is an unexpected answer).
     *
     * @throws DnsProviderResponseException
     */
    private function record(mixed $result, ProviderZoneId $zone): DnsRecord
    {
        return CloudflareMapper::record($result, $zone) ?? throw new DnsProviderResponseException();
    }

    /**
     * The rows of a listing result.
     *
     * @throws DnsProviderResponseException
     *
     * @return list<mixed>
     */
    private function rows(mixed $result): array
    {
        if (!is_array($result) || !array_is_list($result)) {
            throw new DnsProviderResponseException();
        }

        return $result;
    }

    /**
     * A path segment: a Cloudflare id or nothing (no request is sent for another shape).
     *
     * @throws DnsNotFoundException
     */
    private function path(string $id): string
    {
        return CloudflareMapper::isId($id) ? $id : throw new DnsNotFoundException();
    }

    /**
     * The page number of a cursor (`1` .. {@see self::MAX_PAGES}).
     *
     * @throws DnsValidationException `cursor_invalid`
     */
    private function page(?string $cursor): int
    {
        if ($cursor === null) {
            return 1;
        }
        if (preg_match('/\A[1-9][0-9]{0,2}\z/D', $cursor) !== 1 || (int) $cursor > self::MAX_PAGES) {
            throw new DnsValidationException('cursor_invalid');
        }

        return (int) $cursor;
    }

    /**
     * The cursor of the next page, or null on the last (or the {@see self::MAX_PAGES}-th) page.
     */
    private function next(int $page, CloudflareAnswer $answer): ?string
    {
        $pages = CloudflareMapper::pages($answer->info);

        return $pages !== null && $page < $pages[1] && $page < self::MAX_PAGES ? (string) ($page + 1) : null;
    }
}

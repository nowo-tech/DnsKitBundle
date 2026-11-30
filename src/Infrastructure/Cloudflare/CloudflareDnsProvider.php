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
use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function preg_match;

/**
 * The Cloudflare adapter of {@see DnsProviderInterface} (contract section 7.2; every endpoint, field and code is **to
 * verify against the Cloudflare docs**). Paths are built only from validated ids (32 lower-case hex, checked before
 * any call: anything else is "not found" without a request); query strings go through the HTTP client's encoder;
 * pagination is bounded ({@see self::MAX_PAGES}) and only the integers `page` / `total_pages` are read, never a URL
 * from a body. Stateless (worker mode): the token lives in the call's arguments only.
 */
final readonly class CloudflareDnsProvider implements DnsProviderInterface
{
    /** Most pages one listing walks. */
    public const MAX_PAGES = 200;

    /** Zones per page. */
    public const ZONES_PER_PAGE = 50;

    /** Records per page (Cloudflare's maximum is to verify; 100 is safe). */
    public const RECORDS_PER_PAGE = 100;

    /** Lowest explicit TTL (Enterprise allows 30; to verify). */
    public const MIN_TTL = 60;

    /** Accounts checked for an account-owned token. */
    private const MAX_ACCOUNT_TOKEN_CHECKS = 5;

    /** Zone permission strings that prove the write scopes (to verify). */
    private const ZONE_EDIT = '#zone:edit';

    /** DNS write permission string (to verify). */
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
     * (account-owned tokens); then read probes with `per_page=5` and the zones' `permissions` (Q-DNS-7).
     */
    public function verifyToken(#[SensitiveParameter] DnsApiToken $token): TokenCheck
    {
        $now    = $this->clock->now();
        $result = $this->verifyResult($token, 'user/tokens/verify');
        $scopes = TokenCheck::unknownScopes();
        try {
            $accounts                             = $this->listAccounts($token);
            $scopes[DnsScope::AccountRead->value] = ScopeState::Present;
        } catch (DnsScopeMissingException|DnsAuthenticationException) {
            $accounts                             = [];
            $scopes[DnsScope::AccountRead->value] = ScopeState::Missing;
        }
        if ($result === null) {
            foreach (array_slice($accounts, 0, self::MAX_ACCOUNT_TOKEN_CHECKS) as $account) {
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

        return new TokenCheck($status, $id, $check->expiresOn, $check->notBefore, $this->probe($token, $accounts, $scopes), $accounts, $now);
    }

    /**
     * {@inheritDoc}
     */
    public function listAccounts(#[SensitiveParameter] DnsApiToken $token): array
    {
        $accounts = [];
        for ($page = 1; $page <= self::MAX_PAGES; ++$page) {
            $answer = $this->client->call($token, 'GET', 'accounts', ['page' => $page, 'per_page' => 50]);
            foreach ($this->rows($answer->result) as $row) {
                $accounts[] = CloudflareMapper::account($row);
            }
            $pages = CloudflareMapper::pages($answer->info);
            if ($pages === null || $pages[0] >= $pages[1] || count($accounts) >= 50) {
                break;
            }
        }

        return array_slice($accounts, 0, 50);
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
        $answer = $this->client->call($token, 'GET', 'zones', $query);
        $zones  = [];
        foreach ($this->rows($answer->result) as $row) {
            $zones[] = CloudflareMapper::zone($row);
        }

        return new Page($zones, $this->next($page, $answer));
    }

    /**
     * {@inheritDoc}
     */
    public function zoneDetails(#[SensitiveParameter] DnsApiToken $token, Zone $zone): ZoneDetails
    {
        $gaps = [];
        $ssl  = null;

        try {
            $ssl = CloudflareMapper::sslMode($this->client->call($token, 'GET', 'zones/' . $this->path($zone->id->value) . '/settings/ssl')->result);
        } catch (DnsScopeMissingException) {
            $gaps[ZoneDetails::SSL_MODE] = EnrichmentGap::ScopeMissing;
        } catch (DnsNotFoundException|DnsValidationException|DnsProviderResponseException) {
            $gaps[ZoneDetails::SSL_MODE] = EnrichmentGap::NotAvailable;
        }

        $expires = null;

        try {
            $result  = $this->client->call($token, 'GET', 'accounts/' . $this->path($zone->accountId->value) . '/registrar/domains/' . $zone->name->value)->result;
            $expires = CloudflareMapper::date(is_array($result) ? ($result['expires_at'] ?? null) : null);
            if (!$expires instanceof DateTimeImmutable) {
                $gaps[ZoneDetails::REGISTRAR_EXPIRES_ON] = EnrichmentGap::NotAvailable;
            }
        } catch (DnsScopeMissingException) {
            $gaps[ZoneDetails::REGISTRAR_EXPIRES_ON] = EnrichmentGap::ScopeMissing;
        } catch (DnsNotFoundException|DnsValidationException|DnsProviderResponseException) {
            $gaps[ZoneDetails::REGISTRAR_EXPIRES_ON] = EnrichmentGap::NotAvailable;
        }

        return new ZoneDetails($zone, $ssl, $expires, $gaps);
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
        $answer  = $this->client->call($token, 'GET', 'zones/' . $this->path($zone->value) . '/dns_records', $query);
        $rows    = $this->rows($answer->result);
        $records = [];
        foreach ($rows as $row) {
            $record = CloudflareMapper::record($row, $zone);
            if ($record instanceof DnsRecord) {
                $records[] = $record;
            }
        }
        $total = $answer->info['total_count'] ?? null;

        return new Page($records, $this->next($page, $answer), is_int($total) ? $total : count($rows));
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
            $scopes[DnsScope::RegistrarRead->value] = $this->scope(fn (): CloudflareAnswer => $this->client->call($token, 'GET', 'accounts/' . $account . '/registrar/domains', ['per_page' => 5]));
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

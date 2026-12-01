<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Testing;

use Symfony\Component\HttpClient\Response\MockResponse;

use function array_filter;
use function array_map;
use function array_shift;
use function array_slice;
use function array_values;
use function ceil;
use function count;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function max;
use function md5;
use function parse_str;
use function parse_url;
use function preg_match;
use function str_starts_with;
use function strlen;
use function substr;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_PATH;
use const PHP_URL_QUERY;

/**
 * An in-memory Cloudflare API v4 for `MockHttpClient` (tests, demos, the contract kit): the endpoints the kit calls,
 * with the envelope, pagination, 401 / 403 / 404 answers and the "already exists" codes **as the kit assumes them
 * (to verify against the Cloudflare docs)**. Never calls the network; tokens are whatever the test registers.
 *
 * A token sees the zones of its accounts and holds a list of scopes (`DnsScope` values); a missing scope answers 403
 * (code 9109). {@see self::queue()} injects the next answers (429, 5xx, redirects, malformed bodies, timeouts);
 * {@see self::$requests} records method, URL, headers and body of every call. Stateful by design (one instance per
 * test or demo process).
 *
 * @internal test double: for tests and demos only, never a production service; outside the BC promise (ZFN-I4)
 */
final class FakeCloudflareApi
{
    /** Every scope. */
    public const ALL_SCOPES = ['zone_read', 'zone_edit', 'dns_read', 'dns_edit', 'zone_settings_read', 'registrar_read', 'account_read'];

    /** @var list<array{method: string, url: string, headers: list<string>, body: string}> */
    public array $requests = [];

    /** @var array<string, array{status: string, scopes: list<string>, accounts: list<string>, owner: ?string}> */
    private array $tokens = [];

    /** @var array{status: string, scopes: list<string>, accounts: list<string>, owner: ?string}|null the profile of any unregistered token (demos) */
    private ?array $anyToken = null;

    /** @var array<string, string> account id => name */
    private array $accounts = [];

    /** @var array<string, array<string, mixed>> zone id => zone */
    private array $zones = [];

    /** @var array<string, array<string, array<string, mixed>>> zone id => record id => record */
    private array $records = [];

    /** @var list<MockResponse> */
    private array $queued = [];

    /** Id counter. */
    private int $next = 0;

    /**
     * Registers an account.
     */
    public function addAccount(string $id, string $name): self
    {
        $this->accounts[$id] = $name;

        return $this;
    }

    /**
     * Registers a token: its status (`active`, `disabled`, `expired`), scopes, accounts, and the account that owns it
     * (an account-owned token verifies only at `accounts/{owner}/tokens/verify`).
     *
     * @param list<string> $scopes
     * @param list<string> $accounts
     */
    public function addToken(string $token, array $accounts, array $scopes = self::ALL_SCOPES, string $status = 'active', ?string $owner = null): self
    {
        $this->tokens[$token] = ['status' => $status, 'scopes' => $scopes, 'accounts' => $accounts, 'owner' => $owner];

        return $this;
    }

    /**
     * Accepts every well-formed token the test did not register, with these accounts and scopes (demos: the token
     * is generated when the demo runs, so no token is committed anywhere).
     *
     * @param list<string> $accounts
     * @param list<string> $scopes
     */
    public function acceptAnyToken(array $accounts, array $scopes = self::ALL_SCOPES): self
    {
        $this->anyToken = ['status' => 'active', 'scopes' => $scopes, 'accounts' => $accounts, 'owner' => null];

        return $this;
    }

    /**
     * Adds a zone directly (fixture) and returns its id.
     *
     * @param list<string> $permissions the zone object's `permissions`, when sent
     */
    public function addZone(string $account, string $name, string $status = 'active', ?array $permissions = null): string
    {
        $id               = $this->id();
        $this->zones[$id] = ['id' => $id, 'name' => $name, 'status' => $status, 'paused' => false, 'type' => 'full', 'plan' => ['name' => 'Free Website'], 'name_servers' => ['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'], 'original_name_servers' => ['ns1.example-registrar.test'], 'original_registrar' => 'Example Registrar', 'account' => ['id' => $account, 'name' => $this->accounts[$account] ?? ''], 'created_on' => '2026-01-02T03:04:05Z', 'modified_on' => '2026-01-02T03:04:05Z', 'activated_on' => '2026-01-02T03:04:05Z', 'ssl' => 'full', 'registrar_expires_at' => '2027-01-02T00:00:00Z'];
        if ($permissions !== null) {
            $this->zones[$id]['permissions'] = $permissions;
        }
        $this->records[$id] = [];

        return $id;
    }

    /**
     * Adds a record directly (fixture) and returns its id.
     *
     * @param array<string, mixed> $fields `type`, `name`, `content` or `data`, `ttl`, `proxied`, `priority`, `comment`
     */
    public function addRecord(string $zone, array $fields): string
    {
        $id                        = $this->id();
        $this->records[$zone][$id] = ['id' => $id, 'zone_id' => $zone, 'ttl' => 1, 'proxiable' => in_array($fields['type'] ?? '', ['A', 'AAAA', 'CNAME'], true), 'modified_on' => '2026-01-02T03:04:05Z'] + $fields;

        return $id;
    }

    /**
     * Deletes a zone and its records directly (as if someone deleted it in the Cloudflare dashboard).
     */
    public function removeZone(string $zone): self
    {
        unset($this->zones[$zone], $this->records[$zone]);

        return $this;
    }

    /**
     * Deletes a record directly (as if someone deleted it in the Cloudflare dashboard).
     */
    public function removeRecord(string $zone, string $record): self
    {
        unset($this->records[$zone][$record]);

        return $this;
    }

    /**
     * Changes fields of a record directly (as if someone edited it in the Cloudflare dashboard).
     *
     * @param array<string, mixed> $fields
     */
    public function changeRecord(string $zone, string $record, array $fields): self
    {
        if (isset($this->records[$zone][$record])) {
            $this->records[$zone][$record] = $fields + $this->records[$zone][$record];
        }

        return $this;
    }

    /**
     * The next answers, before the simulated API (one per request).
     */
    public function queue(MockResponse ...$responses): self
    {
        foreach ($responses as $response) {
            $this->queued[] = $response;
        }

        return $this;
    }

    /**
     * The zones in memory (assertions).
     *
     * @return array<string, array<string, mixed>>
     */
    public function zones(): array
    {
        return $this->zones;
    }

    /**
     * The records of a zone in memory (assertions).
     *
     * @return array<string, array<string, mixed>>
     */
    public function records(string $zone): array
    {
        return $this->records[$zone] ?? [];
    }

    /**
     * The MockHttpClient callback.
     *
     * @param array<string, mixed> $options
     */
    public function __invoke(string $method, string $url, array $options): MockResponse
    {
        $headers          = is_array($options['headers'] ?? null) ? array_values(array_filter($options['headers'], 'is_string')) : [];
        $body             = is_string($options['body'] ?? null) ? $options['body'] : '';
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        if ($this->queued !== []) {
            return array_shift($this->queued);
        }

        $path  = (string) parse_url($url, PHP_URL_PATH);
        $query = [];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        if (!str_starts_with($path, '/client/v4/')) {
            return self::error(404, 7000);
        }
        $token = null;
        foreach ($headers as $header) {
            if (preg_match('/\AAuthorization: Bearer (\S+)\z/D', $header, $m) === 1) {
                $token = $this->tokens[$m[1]] ?? $this->anyToken;
            }
        }
        $json = $body !== '' ? json_decode($body, true, 16, JSON_THROW_ON_ERROR) : [];

        return $this->route($method, explode('/', substr($path, strlen('/client/v4/'))), $query, is_array($json) ? $json : [], $token);
    }

    /**
     * The answer of one endpoint.
     *
     * @param list<string> $parts
     * @param array<array-key, mixed> $query
     * @param array<array-key, mixed> $json
     * @param array{status: string, scopes: list<string>, accounts: list<string>, owner: ?string}|null $token
     */
    private function route(string $method, array $parts, array $query, array $json, ?array $token): MockResponse
    {
        if ($token === null) {
            return self::error(401, 1000);
        }
        $shape = [];
        foreach ($parts as $i => $part) {
            $shape[] = in_array($i, [1, 3, 4], true) ? '*' : $part;
        }
        $route = $method . ' ' . implode('/', $shape);

        return match ($route) {
            'GET user/*/verify'            => $token['owner'] === null ? $this->verify($token) : self::error(401, 1000),
            'GET accounts'                 => $this->listAccounts($token, $query),
            'GET accounts/*/tokens/*'      => $token['owner'] === ($parts[1] ?? null) ? $this->verify($token) : self::error(401, 1000),
            'GET accounts/*/registrar/*'   => $this->registrar($token, $parts[1] ?? '', null),
            'GET accounts/*/registrar/*/*' => $this->registrar($token, $parts[1] ?? '', $parts[4] ?? ''),
            'GET zones'                    => $this->listZones($token, $query),
            'POST zones'                   => $this->createZone($token, $json),
            'GET zones/*'                  => $this->zoneAnswer($token, $parts[1] ?? '', 'zone_read', static fn (array $zone): MockResponse => self::ok(self::zoneOut($zone))),
            'DELETE zones/*'               => $this->zoneAnswer($token, $parts[1] ?? '', 'zone_edit', function (array $zone): MockResponse {
                unset($this->zones[$this->str($zone['id'] ?? null)], $this->records[$this->str($zone['id'] ?? null)]);

                return self::ok(['id' => $zone['id']]);
            }),
            'GET zones/*/settings/*'       => $this->zoneAnswer($token, $parts[1] ?? '', 'zone_settings_read', static fn (array $zone): MockResponse => self::ok(['id' => 'ssl', 'value' => $zone['ssl']])),
            'GET zones/*/dns_records'      => $this->zoneAnswer($token, $parts[1] ?? '', 'dns_read', fn (array $zone): MockResponse => $this->listRecords($this->str($zone['id'] ?? null), $query)),
            'POST zones/*/dns_records'     => $this->zoneAnswer($token, $parts[1] ?? '', 'dns_edit', fn (array $zone): MockResponse => $this->createRecord($this->str($zone['id'] ?? null), $json)),
            'GET zones/*/dns_records/*'    => $this->recordAnswer($token, $parts, 'dns_read', static fn (array $record): MockResponse => self::ok($record)),
            'PATCH zones/*/dns_records/*'  => $this->recordAnswer($token, $parts, 'dns_edit', fn (array $record): MockResponse => $this->patchRecord($record, $json)),
            'DELETE zones/*/dns_records/*' => $this->recordAnswer($token, $parts, 'dns_edit', function (array $record): MockResponse {
                unset($this->records[$this->str($record['zone_id'] ?? null)][$this->str($record['id'] ?? null)]);

                return self::ok(['id' => $record['id']]);
            }),
            default => self::error(404, 7000),
        };
    }

    /**
     * The verify answer of a token.
     *
     * @param array{status: string, scopes: list<string>, accounts: list<string>, owner: ?string} $token
     */
    private function verify(array $token): MockResponse
    {
        return self::ok(['id' => md5('token' . $token['status']), 'status' => $token['status'], 'not_before' => '2026-01-01T00:00:00Z', 'expires_on' => '2030-01-01T00:00:00Z']);
    }

    /**
     * @param array{status: string, scopes: list<string>, accounts: list<string>, owner: ?string} $token
     * @param array<array-key, mixed> $query
     */
    private function listAccounts(array $token, array $query): MockResponse
    {
        if (!in_array('account_read', $token['scopes'], true)) {
            return self::error(403, 9109);
        }
        $rows = array_map(fn (string $id): array => ['id' => $id, 'name' => $this->accounts[$id] ?? ''], $token['accounts']);

        return $this->page($rows, $query, 50);
    }

    /**
     * @param array{status: string, scopes: list<string>, accounts: list<string>, owner: ?string} $token
     */
    private function registrar(array $token, string $account, ?string $domain): MockResponse
    {
        if (!in_array($account, $token['accounts'], true)) {
            return self::error(404, 7003);
        }
        if (!in_array('registrar_read', $token['scopes'], true)) {
            return self::error(403, 9109);
        }
        if ($domain === null) {
            return self::ok([]);
        }
        foreach ($this->zones as $zone) {
            if ($zone['name'] === $domain) {
                return self::ok(['name' => $domain, 'expires_at' => $zone['registrar_expires_at']]);
            }
        }

        return self::error(404, 7003);
    }

    /**
     * @param array{status: string, scopes: list<string>, accounts: list<string>, owner: ?string} $token
     * @param array<array-key, mixed> $query
     */
    private function listZones(array $token, array $query): MockResponse
    {
        if (!in_array('zone_read', $token['scopes'], true)) {
            return self::error(403, 9109);
        }
        $rows = [];
        foreach ($this->zones as $zone) {
            $account = is_array($zone['account'] ?? null) ? ($zone['account']['id'] ?? null) : null;
            if (in_array($account, $token['accounts'], true) && (!isset($query['name']) || $query['name'] === $zone['name'])) {
                $rows[] = self::zoneOut($zone);
            }
        }

        return $this->page($rows, $query, 50);
    }

    /**
     * @param array{status: string, scopes: list<string>, accounts: list<string>, owner: ?string} $token
     * @param array<array-key, mixed> $json
     */
    private function createZone(array $token, array $json): MockResponse
    {
        $account = is_array($json['account'] ?? null) && is_string($json['account']['id'] ?? null) ? $json['account']['id'] : '';
        $name    = is_string($json['name'] ?? null) ? $json['name'] : '';
        if (!in_array($account, $token['accounts'], true)) {
            return self::error(403, 9109);
        }
        if (!in_array('zone_edit', $token['scopes'], true)) {
            return self::error(403, 9109);
        }
        foreach ($this->zones as $zone) {
            if ($zone['name'] === $name) {
                return self::error(400, 1061);
            }
        }
        $id = $this->addZone($account, $name, 'pending');

        return self::ok(self::zoneOut($this->zones[$id]));
    }

    /**
     * @param array{status: string, scopes: list<string>, accounts: list<string>, owner: ?string} $token
     * @param callable(array<string, mixed>): MockResponse $then
     */
    private function zoneAnswer(array $token, string $id, string $scope, callable $then): MockResponse
    {
        $zone    = $this->zones[$id] ?? null;
        $account = is_array($zone['account'] ?? null) ? ($zone['account']['id'] ?? null) : null;
        if ($zone === null || !in_array($account, $token['accounts'], true)) {
            return self::error(404, 7003);
        }
        if (!in_array($scope, $token['scopes'], true)) {
            return self::error(403, 9109);
        }

        return $then($zone);
    }

    /**
     * @param array{status: string, scopes: list<string>, accounts: list<string>, owner: ?string} $token
     * @param list<string> $parts
     * @param callable(array<string, mixed>): MockResponse $then
     */
    private function recordAnswer(array $token, array $parts, string $scope, callable $then): MockResponse
    {
        return $this->zoneAnswer($token, $parts[1] ?? '', $scope, function (array $zone) use ($parts, $then): MockResponse {
            $record = $this->records[$this->str($zone['id'] ?? null)][$parts[3] ?? ''] ?? null;

            return $record === null ? self::error(404, 81044) : $then($record);
        });
    }

    /**
     * @param array<array-key, mixed> $query
     */
    private function listRecords(string $zone, array $query): MockResponse
    {
        $rows = [];
        foreach ($this->records[$zone] ?? [] as $record) {
            if ((!isset($query['type']) || $query['type'] === $record['type']) && (!isset($query['name']) || $query['name'] === $record['name'])) {
                $rows[] = $record;
            }
        }

        return $this->page($rows, $query, 100);
    }

    /**
     * @param array<array-key, mixed> $json
     */
    private function createRecord(string $zone, array $json): MockResponse
    {
        foreach ($this->records[$zone] ?? [] as $record) {
            if ($record['type'] === ($json['type'] ?? null) && $record['name'] === ($json['name'] ?? null) && ($record['content'] ?? $record['data'] ?? null) === ($json['content'] ?? $json['data'] ?? null)) {
                return self::error(400, 81058);
            }
        }
        $fields = [];
        foreach ($json as $key => $value) {
            $fields[(string) $key] = $value;
        }
        $id = $this->addRecord($zone, $fields);

        return self::ok($this->records[$zone][$id]);
    }

    /**
     * @param array<string, mixed> $record
     * @param array<array-key, mixed> $json
     */
    private function patchRecord(array $record, array $json): MockResponse
    {
        foreach ($json as $key => $value) {
            $record[(string) $key] = $value;
        }
        $this->records[$this->str($record['zone_id'] ?? null)][$this->str($record['id'] ?? null)] = $record;

        return self::ok($record);
    }

    /**
     * A zone as the API shows it (internal fields dropped).
     *
     * @param array<string, mixed> $zone
     *
     * @return array<string, mixed>
     */
    private static function zoneOut(array $zone): array
    {
        unset($zone['ssl'], $zone['registrar_expires_at']);

        return $zone;
    }

    /**
     * One page of rows.
     *
     * @param list<array<array-key, mixed>> $rows
     * @param array<array-key, mixed> $query
     */
    private function page(array $rows, array $query, int $maxPerPage): MockResponse
    {
        $perPage = isset($query['per_page']) && is_string($query['per_page']) ? max(1, (int) $query['per_page']) : 20;
        $perPage = $perPage > $maxPerPage ? $maxPerPage : $perPage;
        $page    = isset($query['page']) && is_string($query['page']) ? max(1, (int) $query['page']) : 1;
        $total   = max(1, (int) ceil(count($rows) / $perPage));

        return self::ok(array_slice($rows, ($page - 1) * $perPage, $perPage), ['page' => $page, 'per_page' => $perPage, 'count' => count($rows), 'total_count' => count($rows), 'total_pages' => $total]);
    }

    /**
     * A success envelope.
     *
     * @param array<string, mixed> $info
     */
    private static function ok(mixed $result, array $info = []): MockResponse
    {
        $envelope = ['success' => true, 'errors' => [], 'messages' => [], 'result' => $result];
        if ($info !== []) {
            $envelope['result_info'] = $info;
        }

        return new MockResponse(json_encode($envelope, JSON_THROW_ON_ERROR), ['http_code' => 200, 'response_headers' => ['content-type: application/json']]);
    }

    /**
     * An error envelope (the message deliberately echoes nothing useful: the kit never reads it).
     */
    public static function error(int $status, int $code): MockResponse
    {
        return new MockResponse(json_encode(['success' => false, 'errors' => [['code' => $code, 'message' => 'error ' . $code]], 'messages' => [], 'result' => null], JSON_THROW_ON_ERROR), ['http_code' => $status, 'response_headers' => ['content-type: application/json']]);
    }

    /**
     * A string value ('' otherwise).
     */
    private function str(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * A new 32-hex id.
     */
    private function id(): string
    {
        return md5('fake-cloudflare-' . ++$this->next);
    }
}

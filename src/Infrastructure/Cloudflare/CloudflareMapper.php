<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Cloudflare;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Nowo\DnsKitBundle\Domain\Dto\DnsRecord;
use Nowo\DnsKitBundle\Domain\Dto\ProviderAccount;
use Nowo\DnsKitBundle\Domain\Dto\RecordInput;
use Nowo\DnsKitBundle\Domain\Dto\RecordPatch;
use Nowo\DnsKitBundle\Domain\Dto\SnapshotWarning;
use Nowo\DnsKitBundle\Domain\Dto\Zone;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Enum\SslMode;
use Nowo\DnsKitBundle\Domain\Enum\ZoneStatus;
use Nowo\DnsKitBundle\Domain\Enum\ZoneType;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Exception\DnsProviderResponseException;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use Nowo\DnsKitBundle\Domain\Value\Priority;
use Nowo\DnsKitBundle\Domain\Value\ProviderAccountId;
use Nowo\DnsKitBundle\Domain\Value\ProviderRecordId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\RecordContent;
use Nowo\DnsKitBundle\Domain\Value\RecordName;
use Nowo\DnsKitBundle\Domain\Value\Ttl;
use Nowo\DnsKitBundle\Domain\Value\ZoneName;

use function array_slice;
use function count;
use function explode;
use function implode;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function mb_substr;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function str_contains;
use function trim;

/**
 * Turns Cloudflare JSON into the kit's DTOs and the kit's inputs into Cloudflare payloads (contract section 7.2).
 *
 * Verified (0.3.1) against the Cloudflare API v4 OpenAPI schema (https://github.com/cloudflare/api-schemas,
 * `openapi.json`, schemas `zones_zone`, `zones_result_info`, `dns-records_dns-record-response`, `dns-records_*Record`,
 * `dns-records_ttl`, `dns-records_priority`, `registrar_registration`) and the DNS docs
 * (https://developers.cloudflare.com/api/resources/zones/, https://developers.cloudflare.com/api/resources/dns/subresources/records/,
 * https://developers.cloudflare.com/dns/manage-dns-records/reference/dns-record-types/):
 *
 * - zone: `id` (32 hex), `name`, `status` (initializing / pending / active / moved), `paused`, `type` (full /
 *   partial / secondary / internal), `account{id,name}`, `plan{name,...}` (deprecated), `name_servers`,
 *   `original_name_servers`, `original_registrar`, `created_on`, `modified_on`, `activated_on`; `owner`, `meta`,
 *   `original_dnshost`, `vanity_name_servers`, `permissions` (legacy, deprecated), `tenant`, `tenant_unit`,
 *   `cname_suffix`, `verification_key` are ignored;
 * - record: `id`, `name` (FQDN, Punycode), `type`, `content`, `proxiable`, `proxied`, `ttl` (1 = automatic, else
 *   30/60-86400), `comment`, `modified_on`; `priority` for MX (and URI; SRV keeps it in `data` too); `data` for CAA
 *   (`flags`, `tag`, `value`) and SRV (`priority`, `weight`, `port`, `target`); `settings`, `meta`, `tags`,
 *   `created_on`, `comment_modified_on`, `tags_modified_on` are ignored. TXT `content` is one or more quoted
 *   character strings (strings over 255 bytes are split by Cloudflare): the reader joins them back;
 * - listings: `result_info{page, per_page, count, total_count, total_pages}`.
 *
 * Every id is checked against {@see self::ID_PATTERN}; texts are cleaned of control characters and bounded. In a
 * listing ({@see self::listedRecord()}, {@see self::listedZone()}) an object the kit cannot read, and a record of a
 * type it does not manage, is skipped with a {@see SnapshotWarning} (codes only); a single-object answer the kit
 * cannot read stays a permanent "unexpected answer" (`DNS_009`, reason `result_invalid`). Unknown and extra fields
 * are ignored everywhere.
 *
 * @internal
 */
final class CloudflareMapper
{
    /** Cloudflare ids: 32 lower-case hex (`maxLength: 32`, hex examples in the schema). */
    public const ID_PATTERN = '/\A[0-9a-f]{32}\z/D';

    /** Most name servers kept. */
    private const MAX_NAME_SERVERS = 16;

    /**
     * Whether an id has the Cloudflare shape.
     */
    public static function isId(string $id): bool
    {
        return preg_match(self::ID_PATTERN, $id) === 1;
    }

    /**
     * A zone object.
     *
     * @throws DnsProviderResponseException
     */
    public static function zone(mixed $row): Zone
    {
        $zone = self::listedZone($row);

        return $zone instanceof Zone ? $zone : throw new DnsProviderResponseException([], 0, DnsProviderResponseException::RESULT_INVALID);
    }

    /**
     * A zone object of a listing, or the warning that skips it.
     */
    public static function listedZone(mixed $row): SnapshotWarning|Zone
    {
        try {
            return self::readZone($row);
        } catch (DnsKitException $e) {
            return new SnapshotWarning(SnapshotWarning::ZONE_MALFORMED, 1, null, null, self::reason($e));
        }
    }

    /**
     * Reads a zone object.
     *
     * @throws DnsKitException
     */
    private static function readZone(mixed $row): Zone
    {
        if (!is_array($row)) {
            throw new DnsValidationException('not_object');
        }
        $account = is_array($row['account'] ?? null) ? $row['account'] : [];
        $plan    = is_array($row['plan'] ?? null) ? $row['plan'] : [];

        return new Zone(
            new ProviderZoneId(self::id($row['id'] ?? null)),
            new ZoneName(self::string($row['name'] ?? null)),
            ZoneStatus::tryFrom(self::string($row['status'] ?? 'unknown')) ?? ZoneStatus::Unknown,
            ($row['paused'] ?? false) === true,
            ZoneType::tryFrom(self::string($row['type'] ?? 'unknown')) ?? ZoneType::Unknown,
            self::text($plan['name'] ?? null, 64),
            self::hosts($row['name_servers'] ?? null),
            self::hosts($row['original_name_servers'] ?? null),
            self::text($row['original_registrar'] ?? null, 128),
            new ProviderAccountId(self::id($account['id'] ?? null)),
            self::text($account['name'] ?? null, 128),
            self::date($row['created_on'] ?? null),
            self::date($row['modified_on'] ?? null),
            self::date($row['activated_on'] ?? null),
        );
    }

    /**
     * An account object.
     *
     * @throws DnsProviderResponseException
     */
    public static function account(mixed $row): ProviderAccount
    {
        if (!is_array($row)) {
            throw new DnsProviderResponseException([], 0, DnsProviderResponseException::RESULT_INVALID);
        }

        return new ProviderAccount(new ProviderAccountId(self::id($row['id'] ?? null)), self::text($row['name'] ?? null, 128) ?? '');
    }

    /**
     * A record object, or null when its type is not managed by the kit (a malformed object is `DNS_009`).
     *
     * @throws DnsProviderResponseException
     */
    public static function record(mixed $row, ProviderZoneId $zone): ?DnsRecord
    {
        $record = self::listedRecord($row, $zone);
        if ($record instanceof DnsRecord) {
            return $record;
        }

        return $record->code === SnapshotWarning::RECORD_TYPE_UNSUPPORTED ? null : throw new DnsProviderResponseException([], 0, DnsProviderResponseException::RESULT_INVALID);
    }

    /**
     * A record object of a listing, or the warning that skips it: "type not managed" (with the provider's type) or
     * "malformed" (with the type and the static reason of the rejected value; never the value).
     */
    public static function listedRecord(mixed $row, ProviderZoneId $zone): DnsRecord|SnapshotWarning
    {
        if (!is_array($row)) {
            return new SnapshotWarning(SnapshotWarning::RECORD_MALFORMED, 1, null, null, 'not_object');
        }
        $type = RecordType::tryFrom(self::string($row['type'] ?? null));
        if ($type === null) {
            return new SnapshotWarning(SnapshotWarning::RECORD_TYPE_UNSUPPORTED, 1, SnapshotWarning::typeKey($row['type'] ?? null));
        }
        $ttl      = $row['ttl'] ?? null;
        $priority = $row['priority'] ?? null;
        $data     = is_array($row['data'] ?? null) ? $row['data'] : null;
        if ($type === RecordType::SRV && $priority === null && $data !== null) {
            $priority = $data['priority'] ?? null;
        }

        try {
            return new DnsRecord(
                new ProviderRecordId(self::id($row['id'] ?? null)),
                $zone,
                $type,
                new RecordName(self::string($row['name'] ?? null)),
                self::content($type, $row['content'] ?? null, $data),
                new Ttl(is_int($ttl) ? $ttl : -1),
                is_bool($row['proxied'] ?? null) ? $row['proxied'] : null,
                ($row['proxiable'] ?? false) === true,
                $type->needsPriority() ? new Priority(is_int($priority) ? $priority : -1) : null,
                self::text($row['comment'] ?? null, 100),
                self::date($row['modified_on'] ?? null),
            );
        } catch (DnsKitException $e) {
            return new SnapshotWarning(SnapshotWarning::RECORD_MALFORMED, 1, $type->value, null, self::reason($e));
        }
    }

    /**
     * The static reason of a rejected value (`id_invalid` for an id, the validation key otherwise).
     */
    private static function reason(DnsKitException $e): string
    {
        return $e instanceof DnsValidationException ? $e->reason : 'id_invalid';
    }

    /**
     * The SSL mode of a zone setting object.
     */
    public static function sslMode(mixed $result): SslMode
    {
        $value = is_array($result) ? ($result['value'] ?? null) : null;

        return is_string($value) ? SslMode::tryFrom($value) ?? SslMode::Unknown : SslMode::Unknown;
    }

    /**
     * The payload of a new record.
     *
     * @return array<string, mixed>
     */
    public static function createPayload(RecordInput $input): array
    {
        $payload = ['type' => $input->type->value, 'name' => $input->name->value, 'ttl' => $input->ttl->seconds] + self::contentPayload($input->content, $input->priority);
        if ($input->proxied !== null) {
            $payload['proxied'] = $input->proxied;
        }
        if ($input->comment !== null) {
            $payload['comment'] = $input->comment;
        }

        return $payload;
    }

    /**
     * The payload of a record change (the patch's fields only).
     *
     * @return array<string, mixed>
     */
    public static function patchPayload(RecordPatch $patch, DnsRecord $current): array
    {
        $payload = [];
        if ($patch->content instanceof RecordContent) {
            $payload += self::contentPayload($patch->content, $patch->priority ?? $current->priority);
        } elseif ($patch->priority instanceof Priority) {
            $payload += $current->type === RecordType::SRV ? self::contentPayload($current->content, $patch->priority) : ['priority' => $patch->priority->value];
        }
        if ($patch->ttl instanceof Ttl) {
            $payload['ttl'] = $patch->ttl->seconds;
        }
        if ($patch->proxied !== null) {
            $payload['proxied'] = $patch->proxied;
        }
        if ($patch->comment !== null || $patch->clearComment) {
            $payload['comment'] = $patch->clearComment ? null : $patch->comment;
        }

        return $payload;
    }

    /**
     * The `page` / `total_pages` integers of a `result_info`, or null when absent.
     *
     * @param array<array-key, mixed> $info
     *
     * @return array{int, int}|null
     */
    public static function pages(array $info): ?array
    {
        $page  = $info['page'] ?? null;
        $total = $info['total_pages'] ?? null;

        return is_int($page) && is_int($total) ? [$page, $total] : null;
    }

    /**
     * The content fields of a payload: `content` for plain types, `data` for CAA / SRV, `priority` for MX (SRV keeps
     * it in `data`).
     *
     * @return array<string, mixed>
     */
    private static function contentPayload(RecordContent $content, ?Priority $priority): array
    {
        if ($content->type === RecordType::SRV) {
            return ['data' => ($content->data ?? []) + ['priority' => $priority->value ?? 0]];
        }
        if ($content->type === RecordType::CAA) {
            return ['data' => $content->data];
        }
        $payload = ['content' => $content->value];
        if ($content->type === RecordType::MX && $priority instanceof Priority) {
            $payload['priority'] = $priority->value;
        }

        return $payload;
    }

    /**
     * The content of a record from its `content` or `data`.
     *
     * @param array<array-key, mixed>|null $data
     *
     * @throws DnsKitException
     */
    private static function content(RecordType $type, mixed $content, ?array $data): RecordContent
    {
        if ($type === RecordType::CAA && $data !== null) {
            return RecordContent::caaOf(is_int($data['flags'] ?? null) ? $data['flags'] : 0, self::string($data['tag'] ?? null), self::string($data['value'] ?? null));
        }
        if ($type === RecordType::SRV && $data !== null) {
            return RecordContent::srvOf(is_int($data['weight'] ?? null) ? $data['weight'] : -1, is_int($data['port'] ?? null) ? $data['port'] : -1, self::string($data['target'] ?? null));
        }
        $text = self::string($content);
        if ($type === RecordType::TXT) {
            $text = self::txt($text);
        } elseif ($type === RecordType::SRV) {
            $text = self::srvText($text);
        }

        return RecordContent::of($type, $text);
    }

    /**
     * A TXT content as the kit keeps it: Cloudflare sends one or more quoted character strings (RFC 1035; it splits
     * strings over 255 bytes), joined back here when none holds an escape; any other text is kept as sent.
     */
    private static function txt(string $text): string
    {
        if (str_contains($text, '\\') || preg_match('/\A"[^"]*"(?:[ \t]+"[^"]*")*\z/D', $text) !== 1) {
            return $text;
        }
        preg_match_all('/"([^"]*)"/', $text, $parts);

        return implode('', $parts[1]);
    }

    /**
     * An SRV content without `data`: `weight port target`, or `priority weight port target` with the priority
     * dropped (it is read from `priority`).
     */
    private static function srvText(string $text): string
    {
        $parts = explode(' ', trim($text));

        return count($parts) === 4 ? implode(' ', array_slice($parts, 1)) : $text;
    }

    /**
     * A Cloudflare id.
     *
     * @throws DnsProviderResponseException
     */
    private static function id(mixed $value): string
    {
        return is_string($value) && self::isId($value) ? $value : throw new DnsProviderResponseException([], 0, DnsProviderResponseException::RESULT_INVALID);
    }

    /**
     * A string field ('' when absent or not a string).
     */
    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * Display text: valid UTF-8, control and format characters removed, trimmed, at most `$max` characters; null when
     * empty.
     */
    private static function text(mixed $value, int $max): ?string
    {
        if (!is_string($value) || preg_match('//u', $value) !== 1) {
            return null;
        }
        $clean = trim((string) preg_replace('/[\p{Cc}\p{Cf}]/u', '', $value));

        return $clean === '' ? null : mb_substr($clean, 0, $max);
    }

    /**
     * A list of host names (name servers): valid names only, at most 16.
     *
     * @return list<string>
     */
    private static function hosts(mixed $value): array
    {
        $hosts = [];
        foreach (is_array($value) ? array_slice($value, 0, self::MAX_NAME_SERVERS) : [] as $host) {
            $ascii = is_string($host) ? ZoneName::toAscii($host) : null;
            if ($ascii !== null && preg_match('/\A[a-z0-9.-]{1,253}\z/D', $ascii) === 1) {
                $hosts[] = $ascii;
            }
        }

        return $hosts;
    }

    /**
     * An ISO 8601 instant in UTC, or null.
     */
    public static function date(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}(?:T[0-9:.]+(?:Z|[+-][0-9]{2}:?[0-9]{2})?)?\z/D', $value) !== 1) {
            return null;
        }

        try {
            return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'));
        } catch (Exception) {
            return null;
        }
    }
}

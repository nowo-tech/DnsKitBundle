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
use Nowo\DnsKitBundle\Domain\Dto\Zone;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Enum\SslMode;
use Nowo\DnsKitBundle\Domain\Enum\ZoneStatus;
use Nowo\DnsKitBundle\Domain\Enum\ZoneType;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Exception\DnsProviderResponseException;
use Nowo\DnsKitBundle\Domain\Value\Priority;
use Nowo\DnsKitBundle\Domain\Value\ProviderAccountId;
use Nowo\DnsKitBundle\Domain\Value\ProviderRecordId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\RecordContent;
use Nowo\DnsKitBundle\Domain\Value\RecordName;
use Nowo\DnsKitBundle\Domain\Value\Ttl;
use Nowo\DnsKitBundle\Domain\Value\ZoneName;

use function array_slice;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function mb_substr;
use function preg_match;
use function preg_replace;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;

/**
 * Turns Cloudflare JSON into the kit's DTOs and the kit's inputs into Cloudflare payloads (contract section 7.2;
 * field names and the CAA / SRV `data` shapes are **to verify against the Cloudflare docs**). Every id is checked
 * against {@see self::ID_PATTERN}; texts are cleaned of control characters and bounded; a malformed object is a
 * permanent "unexpected answer" (`DNS_009`); records of types the kit does not manage are skipped.
 *
 * @internal
 */
final class CloudflareMapper
{
    /** Cloudflare ids: 32 lower-case hex (to verify). */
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
        if (!is_array($row)) {
            throw new DnsProviderResponseException();
        }
        $account = is_array($row['account'] ?? null) ? $row['account'] : [];
        $plan    = is_array($row['plan'] ?? null) ? $row['plan'] : [];

        try {
            $name = new ZoneName(self::string($row['name'] ?? null));
        } catch (DnsKitException) {
            throw new DnsProviderResponseException();
        }

        return new Zone(
            new ProviderZoneId(self::id($row['id'] ?? null)),
            $name,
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
            throw new DnsProviderResponseException();
        }

        return new ProviderAccount(new ProviderAccountId(self::id($row['id'] ?? null)), self::text($row['name'] ?? null, 128) ?? '');
    }

    /**
     * A record object, or null when its type is not managed by the kit.
     *
     * @throws DnsProviderResponseException
     */
    public static function record(mixed $row, ProviderZoneId $zone): ?DnsRecord
    {
        if (!is_array($row)) {
            throw new DnsProviderResponseException();
        }
        $type = RecordType::tryFrom(self::string($row['type'] ?? null));
        if ($type === null) {
            return null;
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
        } catch (DnsKitException) {
            throw new DnsProviderResponseException();
        }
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
        if ($type === RecordType::TXT && strlen($text) >= 2 && str_starts_with($text, '"') && str_ends_with($text, '"') && preg_match('/\A"[^"]*"\z/D', $text) === 1) {
            $text = substr($text, 1, -1);
        }

        return RecordContent::of($type, $text);
    }

    /**
     * A Cloudflare id.
     *
     * @throws DnsProviderResponseException
     */
    private static function id(mixed $value): string
    {
        return is_string($value) && self::isId($value) ? $value : throw new DnsProviderResponseException();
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

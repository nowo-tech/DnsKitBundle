<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Dto;

use function array_slice;
use function array_values;
use function count;
use function is_array;
use function is_int;
use function is_string;
use function preg_match;

/**
 * Something a refresh left out without failing (0.3.1): "skipped N records of type X", a malformed provider object,
 * or an optional section that is unavailable. Codes, types and reasons only: never a record's content, a name, a
 * provider message or a token.
 *
 * - {@see self::RECORD_TYPE_UNSUPPORTED}: records of a type the kit does not manage (`recordType` = the provider's
 *   type, for example `NS` or `OPENPGPKEY`; `OTHER` when it is not a plain type name).
 * - {@see self::RECORD_MALFORMED}: records the kit could not read (`recordType` when known, `reason` = a static key
 *   such as `content_invalid`, `record_name_invalid`, `ttl_out_of_range`, `priority_out_of_range`, `id_invalid`,
 *   `not_object`).
 * - {@see self::ZONE_MALFORMED}: zones of a listing the kit could not read (`reason` as above).
 * - {@see self::SECTION_UNAVAILABLE}: an optional section (`section` = `ssl_mode` / `registrar_expires_on`) the token
 *   may not read (`reason` = {@see self::REASON_PERMISSION}).
 */
final readonly class SnapshotWarning
{
    /** Records of a type the kit does not manage were skipped. */
    public const RECORD_TYPE_UNSUPPORTED = 'record_type_unsupported';

    /** Records the kit could not read were skipped. */
    public const RECORD_MALFORMED = 'record_malformed';

    /** Zones the kit could not read were skipped. */
    public const ZONE_MALFORMED = 'zone_malformed';

    /** An optional section is unavailable. */
    public const SECTION_UNAVAILABLE = 'section_unavailable';

    /** The token lacks the permission of the section. */
    public const REASON_PERMISSION = 'permission';

    /** Most distinct warnings kept per zone or run (later distinct ones are dropped; counts of kept ones still add up). */
    public const MAX = 32;

    /** The shape of every key (code, type, section, reason). */
    private const KEY = '/\A[A-Za-z0-9_]{1,64}\z/D';

    /**
     * Holds the warning.
     */
    public function __construct(
        public string $code,
        public int $count = 1,
        public ?string $recordType = null,
        public ?string $section = null,
        public ?string $reason = null,
    ) {
    }

    /**
     * A record type as the provider names it, reduced to a safe key (`OTHER` when it is not 1-16 of A-Z / 0-9).
     */
    public static function typeKey(mixed $type): string
    {
        return is_string($type) && preg_match('/\A[A-Z0-9]{1,16}\z/D', $type) === 1 ? $type : 'OTHER';
    }

    /**
     * Warnings merged by (code, type, section, reason), counts summed, at most {@see self::MAX} entries.
     *
     * @param list<self> ...$lists
     *
     * @return list<self>
     */
    public static function merge(array ...$lists): array
    {
        $merged = [];
        foreach ($lists as $list) {
            foreach ($list as $warning) {
                $key = $warning->key();
                if (isset($merged[$key])) {
                    $merged[$key] = new self($warning->code, $merged[$key]->count + $warning->count, $warning->recordType, $warning->section, $warning->reason);
                } elseif (count($merged) < self::MAX) {
                    $merged[$key] = $warning;
                }
            }
        }

        return array_values($merged);
    }

    /**
     * The JSON form kept with a zone of the snapshot.
     *
     * @return array{code: string, count: int, record_type: ?string, section: ?string, reason: ?string}
     */
    public function toArray(): array
    {
        return ['code' => $this->code, 'count' => $this->count, 'record_type' => $this->recordType, 'section' => $this->section, 'reason' => $this->reason];
    }

    /**
     * The warnings of a stored JSON list (rows of another shape are dropped).
     *
     * @return list<self>
     */
    public static function listFromArray(mixed $rows): array
    {
        $warnings = [];
        foreach (is_array($rows) ? array_slice($rows, 0, self::MAX) : [] as $row) {
            if (!is_array($row) || !self::isKey($row['code'] ?? null) || !is_int($row['count'] ?? null) || $row['count'] < 1) {
                continue;
            }
            $warnings[] = new self($row['code'], $row['count'], self::optional($row['record_type'] ?? null), self::optional($row['section'] ?? null), self::optional($row['reason'] ?? null));
        }

        return $warnings;
    }

    /**
     * The merge key.
     */
    private function key(): string
    {
        return $this->code . '|' . ($this->recordType ?? '') . '|' . ($this->section ?? '') . '|' . ($this->reason ?? '');
    }

    /**
     * An optional key, null when absent or of another shape.
     */
    private static function optional(mixed $value): ?string
    {
        return self::isKey($value) ? $value : null;
    }

    /**
     * Whether a value is a safe key.
     *
     * @phpstan-assert-if-true string $value
     */
    private static function isKey(mixed $value): bool
    {
        return is_string($value) && preg_match(self::KEY, $value) === 1;
    }
}

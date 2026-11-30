<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Dbal;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;

use function is_array;
use function is_int;
use function is_numeric;
use function is_string;
use function json_decode;
use function json_encode;
use function preg_match;
use function substr;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Value conversions of the DBAL stores: instants stored in UTC as `Y-m-d H:i:s`, JSON with exceptions on, integers
 * from drivers that return strings.
 *
 * @internal
 */
final class DbalValues
{
    /** The stored instant format. */
    public const FORMAT = 'Y-m-d H:i:s';

    /**
     * An instant for storage (UTC), or null.
     */
    public static function instant(?DateTimeImmutable $value): ?string
    {
        return $value?->setTimezone(new DateTimeZone('UTC'))->format(self::FORMAT);
    }

    /**
     * A stored instant, or null (fractions and zone suffixes of some drivers are dropped).
     */
    public static function readInstant(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}/', $value) !== 1) {
            return null;
        }
        $text   = substr($value, 0, 19);
        $parsed = DateTimeImmutable::createFromFormat('!' . self::FORMAT, $text, new DateTimeZone('UTC'));

        return $parsed !== false && $parsed->format(self::FORMAT) === $text ? $parsed : null;
    }

    /**
     * JSON text of a value.
     *
     * @throws JsonException
     */
    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * A decoded JSON array, or [] when the value is not a JSON array.
     *
     * @return array<array-key, mixed>
     */
    public static function readJson(mixed $value): array
    {
        if (!is_string($value)) {
            return [];
        }

        try {
            $decoded = json_decode($value, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * An integer column.
     */
    public static function int(mixed $value): int
    {
        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : 0);
    }

    /**
     * A string column, or null.
     */
    public static function string(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}

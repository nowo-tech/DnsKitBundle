<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Value;

use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;

use function array_slice;
use function count;
use function explode;
use function implode;
use function preg_match;
use function str_ends_with;
use function strlen;

/**
 * A record name as an FQDN (no trailing dot, ASCII, lower case, at most 253 characters). Labels are 1-63 characters
 * of a-z, 0-9, "-" and "_"; a wildcard `*` is allowed as the left-most label only. {@see self::inZone()} reads `@`,
 * a relative name or an FQDN inside the zone.
 */
final readonly class RecordName
{
    /** One label (anchored, `/D`). */
    private const LABEL = '/\A[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?\z/D';

    /** The FQDN. */
    public string $value;

    /**
     * @param string $fqdn a fully qualified name (one trailing dot allowed)
     *
     * @throws DnsValidationException `record_name_invalid`
     */
    public function __construct(string $fqdn)
    {
        $ascii = ZoneName::toAscii($fqdn);
        if ($ascii === null || strlen($ascii) > 253) {
            throw new DnsValidationException('record_name_invalid');
        }
        $labels = explode('.', $ascii);
        if (count($labels) < 2) {
            throw new DnsValidationException('record_name_invalid');
        }
        foreach ($labels as $i => $label) {
            if (($label !== '*' || $i !== 0) && preg_match(self::LABEL, $label) !== 1) {
                throw new DnsValidationException('record_name_invalid');
            }
        }
        $this->value = $ascii;
    }

    /**
     * `@`, a name relative to the zone, or an FQDN inside it.
     *
     * @throws DnsValidationException `record_name_invalid`, or `record_name_outside_zone` for an FQDN of another zone
     */
    public static function inZone(string $name, ZoneName $zone): self
    {
        if ($name === '@' || $name === '') {
            return new self($zone->value);
        }
        $ascii = ZoneName::toAscii($name);
        if ($ascii === null) {
            throw new DnsValidationException('record_name_invalid');
        }
        if (str_ends_with($name, '.')) {
            $fqdn = new self($ascii);

            return $fqdn->belongsTo($zone) ? $fqdn : throw new DnsValidationException('record_name_outside_zone');
        }
        if ($ascii === $zone->value || str_ends_with($ascii, '.' . $zone->value)) {
            return new self($ascii);
        }

        return new self($ascii . '.' . $zone->value);
    }

    /**
     * Whether the name is the zone apex or below it.
     */
    public function belongsTo(ZoneName $zone): bool
    {
        return $this->value === $zone->value || str_ends_with($this->value, '.' . $zone->value);
    }

    /**
     * Whether the name has the SRV shape `_service._proto.name`.
     */
    public function isServiceName(): bool
    {
        $labels = explode('.', $this->value);

        return count($labels) >= 3 && preg_match('/\A_[a-z0-9-]{1,62}\z/D', $labels[0]) === 1 && preg_match('/\A_[a-z0-9-]{1,62}\z/D', $labels[1]) === 1;
    }

    /**
     * The labels below the first `$skip` ones (helper for display).
     */
    public function parent(int $skip = 1): string
    {
        return implode('.', array_slice(explode('.', $this->value), $skip));
    }
}

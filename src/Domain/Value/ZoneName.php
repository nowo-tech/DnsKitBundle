<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Value;

use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;

use function count;
use function explode;
use function idn_to_ascii;
use function idn_to_utf8;
use function is_string;
use function preg_match;
use function str_ends_with;
use function strlen;
use function strtolower;
use function substr;

use const IDNA_DEFAULT;
use const IDNA_NONTRANSITIONAL_TO_ASCII;
use const IDNA_NONTRANSITIONAL_TO_UNICODE;
use const INTL_IDNA_VARIANT_UTS46;

/**
 * A zone (domain) name: an FQDN without the trailing dot, ASCII (IDN through UTS #46 non-transitional), lower case,
 * at most 253 characters, labels of 1-63 characters of a-z, 0-9 and "-" (not at the ends), at least two labels.
 * {@see self::unicode()} is the display form.
 */
final readonly class ZoneName
{
    /** One label (anchored, `/D`). */
    private const LABEL = '/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/D';

    /** The ASCII name. */
    public string $value;

    /**
     * @param string $value an ASCII or Unicode name, one trailing dot allowed
     *
     * @throws DnsValidationException `zone_name_invalid`
     */
    public function __construct(string $value)
    {
        $ascii = self::toAscii($value);
        if ($ascii === null) {
            throw new DnsValidationException('zone_name_invalid');
        }
        $labels = explode('.', $ascii);
        if (count($labels) < 2 || strlen($ascii) > 253) {
            throw new DnsValidationException('zone_name_invalid');
        }
        foreach ($labels as $label) {
            if (preg_match(self::LABEL, $label) !== 1) {
                throw new DnsValidationException('zone_name_invalid');
            }
        }
        $this->value = $ascii;
    }

    /**
     * The display (Unicode) form; the ASCII form when it cannot be converted.
     */
    public function unicode(): string
    {
        $unicode = idn_to_utf8($this->value, IDNA_DEFAULT | IDNA_NONTRANSITIONAL_TO_UNICODE, INTL_IDNA_VARIANT_UTS46);

        return is_string($unicode) && $unicode !== '' ? $unicode : $this->value;
    }

    /**
     * Byte-exact equality of the ASCII forms.
     */
    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    /**
     * The ASCII, lower-case form of a host name without its trailing dot, or null when it is not one: valid UTF-8,
     * no space or control character, IDN converted through UTS #46 non-transitional.
     */
    public static function toAscii(string $value): ?string
    {
        if ($value === '' || preg_match('//u', $value) !== 1 || preg_match('/[\s\p{Cc}\p{Cf}]/u', $value) === 1) {
            return null;
        }
        if (str_ends_with($value, '.')) {
            $value = substr($value, 0, -1);
        }
        if (preg_match('/[^\x21-\x7E]/', $value) === 1) {
            $converted = idn_to_ascii($value, IDNA_DEFAULT | IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
            if (!is_string($converted) || $converted === '') {
                return null;
            }
            $value = $converted;
        }
        $value = strtolower($value);

        return $value === '' ? null : $value;
    }
}

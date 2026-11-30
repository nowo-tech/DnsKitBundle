<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Value;

use Normalizer;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;

use function is_string;
use function mb_strlen;
use function mb_strtolower;
use function preg_match;
use function trim;

/**
 * The tenant's name for a connection: 1-80 characters after NFC normalisation and trimming of spaces, valid UTF-8,
 * no control, format or bidi character. {@see self::key()} (lower-cased NFC) is the per-tenant unique key, so
 * "Main" and "main" cannot both exist.
 */
final readonly class ConnectionLabel
{
    /** Longest label in characters. */
    public const MAX = 80;

    /** The normalised label. */
    public string $value;

    /**
     * @throws DnsValidationException
     */
    public function __construct(string $value)
    {
        if (preg_match('//u', $value) !== 1) {
            throw new DnsValidationException('label_invalid');
        }
        $normalised = Normalizer::normalize($value, Normalizer::FORM_C);
        $normalised = is_string($normalised) ? trim($normalised, ' ') : '';
        if ($normalised === '' || mb_strlen($normalised) > self::MAX || preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $normalised) === 1) {
            throw new DnsValidationException('label_invalid');
        }
        $this->value = $normalised;
    }

    /**
     * The unique key: lower-cased NFC.
     */
    public function key(): string
    {
        return mb_strtolower($this->value, 'UTF-8');
    }
}

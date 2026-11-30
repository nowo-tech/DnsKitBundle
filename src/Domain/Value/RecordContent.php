<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Value;

use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;

use function count;
use function explode;
use function filter_var;
use function inet_ntop;
use function inet_pton;
use function is_string;
use function mb_strlen;
use function preg_match;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function substr;

use const FILTER_FLAG_IPV4;
use const FILTER_FLAG_IPV6;
use const FILTER_VALIDATE_IP;

/**
 * The content of a record, validated for its type (contract section 5.3): A (IPv4 without leading zeros), AAAA
 * (IPv6, compressed canonical form), CNAME / MX (host name), TXT (1-2048 printable UTF-8 characters), CAA
 * (`<flags> <tag> "<value>"`, tag `issue` / `issuewild` / `iodef`, value up to 255 characters) and SRV
 * (`<weight> <port> <target>`). {@see self::$value} is the canonical text; {@see self::$data} the structured form of
 * CAA and SRV the adapter sends. At most 4096 bytes. (TXT limit and CAA / SRV shapes: to verify against the
 * Cloudflare docs.).
 */
final readonly class RecordContent
{
    /** Longest content in bytes. */
    public const MAX_BYTES = 4096;

    /** Longest TXT content in characters. */
    public const MAX_TXT = 2048;

    /**
     * @param array<string, int|string>|null $data
     */
    private function __construct(public RecordType $type, public string $value, public ?array $data)
    {
    }

    /**
     * Validates a content text for a type.
     *
     * @throws DnsValidationException `content_invalid`
     */
    public static function of(RecordType $type, string $text): self
    {
        if ($text === '' || strlen($text) > self::MAX_BYTES || preg_match('//u', $text) !== 1) {
            throw new DnsValidationException('content_invalid');
        }

        return match ($type) {
            RecordType::A                     => self::ipv4($text),
            RecordType::AAAA                  => self::ipv6($text),
            RecordType::CNAME, RecordType::MX => new self($type, self::host($text), null),
            RecordType::TXT                   => self::txt($text),
            RecordType::CAA                   => self::caa($text),
            RecordType::SRV                   => self::srv($text),
        };
    }

    /**
     * The CAA content from its parts.
     *
     * @throws DnsValidationException `content_invalid`
     */
    public static function caaOf(int $flags, string $tag, string $value): self
    {
        return self::caa($flags . ' ' . $tag . ' "' . $value . '"');
    }

    /**
     * The SRV content from its parts.
     *
     * @throws DnsValidationException `content_invalid`
     */
    public static function srvOf(int $weight, int $port, string $target): self
    {
        return self::srv($weight . ' ' . $port . ' ' . $target);
    }

    /**
     * Whether the type keeps its value out of events and audit (TXT, Q-DNS-6).
     */
    public function isSensitive(): bool
    {
        return $this->type === RecordType::TXT;
    }

    /**
     * Byte-exact equality of type and canonical text.
     */
    public function equals(self $other): bool
    {
        return $this->type === $other->type && $this->value === $other->value;
    }

    private static function ipv4(string $text): self
    {
        if (filter_var($text, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false || preg_match('/(?:\A|\.)0[0-9]/', $text) === 1) {
            throw new DnsValidationException('content_invalid');
        }

        return new self(RecordType::A, $text, null);
    }

    private static function ipv6(string $text): self
    {
        $packed    = filter_var($text, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false ? false : inet_pton($text);
        $canonical = is_string($packed) ? inet_ntop($packed) : false;
        if (!is_string($canonical)) {
            throw new DnsValidationException('content_invalid');
        }

        return new self(RecordType::AAAA, $canonical, null);
    }

    private static function host(string $text): string
    {
        $ascii = ZoneName::toAscii($text);
        if ($ascii === null || strlen($ascii) > 253) {
            throw new DnsValidationException('content_invalid');
        }
        foreach (explode('.', $ascii) as $label) {
            if (preg_match('/\A[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?\z/D', $label) !== 1) {
                throw new DnsValidationException('content_invalid');
            }
        }

        return $ascii;
    }

    private static function txt(string $text): self
    {
        if (mb_strlen($text, 'UTF-8') > self::MAX_TXT || preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $text) === 1) {
            throw new DnsValidationException('content_invalid');
        }

        return new self(RecordType::TXT, $text, null);
    }

    private static function caa(string $text): self
    {
        if (preg_match('/\A([0-9]{1,3}) (issue|issuewild|iodef) (.+)\z/D', $text, $m) !== 1 || (int) $m[1] > 255) {
            throw new DnsValidationException('content_invalid');
        }
        $value = $m[3];
        if (strlen($value) >= 2 && str_starts_with($value, '"') && str_ends_with($value, '"')) {
            $value = substr($value, 1, -1);
        }
        if ($value === '' || strlen($value) > 255 || preg_match('/["\\\\\p{Cc}]/u', $value) === 1) {
            throw new DnsValidationException('content_invalid');
        }
        $flags = (int) $m[1];

        return new self(RecordType::CAA, $flags . ' ' . $m[2] . ' "' . $value . '"', ['flags' => $flags, 'tag' => $m[2], 'value' => $value]);
    }

    private static function srv(string $text): self
    {
        $parts = explode(' ', $text);
        if (count($parts) !== 3 || preg_match('/\A[0-9]{1,5}\z/D', $parts[0]) !== 1 || preg_match('/\A[0-9]{1,5}\z/D', $parts[1]) !== 1) {
            throw new DnsValidationException('content_invalid');
        }
        $weight = (int) $parts[0];
        $port   = (int) $parts[1];
        if ($weight > 65535 || $port > 65535) {
            throw new DnsValidationException('content_invalid');
        }
        $target = self::host($parts[2]);

        return new self(RecordType::SRV, $weight . ' ' . $port . ' ' . $target, ['weight' => $weight, 'port' => $port, 'target' => $target]);
    }
}

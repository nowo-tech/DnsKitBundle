<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Value;

use Generator;
use JsonSerializable;
use LogicException;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use SensitiveParameter;
use Stringable;

use function is_string;
use function preg_match;
use function substr;

/**
 * A provider API token in clear (contract section 5.1 and 12; CrmKit `HubSpotToken` pattern). 20-512 visible ASCII
 * characters without spaces (no header injection); the Cloudflare global API key shape (37 lower-case hex, F8) is
 * refused before any call, with the reason `token_global_key`.
 *
 * The plaintext is not a property value: it lives in the local frame of a suspended generator, which no dumper can
 * read, so `var_dump()`, `print_r()`, `var_export()`, Symfony's VarDumper, `(array)` casts and exception traces show
 * no value. It is never cloned or serialised; `__toString()` and `jsonSerialize()` give `[redacted]`. Only the HTTP
 * client ({@see self::reveal()}) and the secret box read it; {@see self::last4()} is the only part ever shown.
 */
final readonly class DnsApiToken implements JsonSerializable, Stringable
{
    /** The accepted shape (anchored, `/D`). */
    public const PATTERN = '/\A[\x21-\x7E]{20,512}\z/D';

    /** The Cloudflare global API key shape, refused (anchored, `/D`). */
    public const GLOBAL_KEY_PATTERN = '/\A[0-9a-f]{37}\z/D';

    /** What every redacted view shows. */
    public const REDACTED = '[redacted]';

    /** Yields the plaintext from its own frame. */
    private Generator $value;

    /**
     * @param string $value the token as pasted
     *
     * @throws DnsValidationException `token_global_key` for a global API key, `token_invalid` for any other shape
     */
    public function __construct(#[SensitiveParameter] string $value)
    {
        if (preg_match(self::GLOBAL_KEY_PATTERN, $value) === 1) {
            throw new DnsValidationException('token_global_key');
        }
        if (preg_match(self::PATTERN, $value) !== 1) {
            throw new DnsValidationException('token_invalid');
        }
        $this->value = (static function (#[SensitiveParameter] string $plaintext): Generator {
            while (true) {
                yield $plaintext;
            }
        })($value);
    }

    /**
     * Never cloned.
     *
     * @throws LogicException always
     */
    public function __clone()
    {
        throw new LogicException('A DNS API token is never cloned.');
    }

    /**
     * The token in clear (the `Authorization: Bearer` header and the secret box only).
     */
    public function reveal(): string
    {
        $plaintext = $this->value->current();

        return is_string($plaintext) ? $plaintext : '';
    }

    /**
     * Its last four characters, the only part ever shown or stored in clear.
     */
    public function last4(): string
    {
        return substr($this->reveal(), -4);
    }

    /**
     * No value in dumps.
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['value' => self::REDACTED];
    }

    /**
     * Never serialised.
     *
     * @throws LogicException always
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('A DNS API token is never serialised.');
    }

    /**
     * Never unserialised.
     *
     * @param array<string, mixed> $data
     *
     * @throws LogicException always
     */
    public function __unserialize(array $data): void
    {
        throw new LogicException('A DNS API token is never unserialised.');
    }

    /**
     * `[redacted]`.
     */
    public function __toString(): string
    {
        return self::REDACTED;
    }

    /**
     * `[redacted]`.
     */
    public function jsonSerialize(): string
    {
        return self::REDACTED;
    }
}

<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Value;

use Nowo\DnsKitBundle\Domain\Exception\DnsSecretUnsealException;

use function count;
use function explode;
use function preg_match;
use function strlen;

/**
 * A sealed token as stored: `v1.<key_id>.<base64url(payload)>` (contract section 12.2), at most 4 KiB. The key id is
 * not secret; the payload is the secret box's output.
 */
final readonly class SealedSecret
{
    /** Pattern of a key id (anchored, `/D`). */
    public const KEY_ID_PATTERN = '/\A[a-z0-9_-]{1,16}\z/D';

    /** Longest envelope in bytes. */
    public const MAX_BYTES = 4096;

    /** Key id and payload of the blank envelope a removed connection keeps until its row is purged (no secret). */
    public const REMOVED = 'removed';

    /**
     * @param string $keyId the sealing key's id
     * @param string $payload base64url (no padding) of the box's output
     *
     * @throws DnsSecretUnsealException a malformed key id or payload
     */
    public function __construct(public string $keyId, public string $payload)
    {
        if (preg_match(self::KEY_ID_PATTERN, $keyId) !== 1 || preg_match('/\A[A-Za-z0-9_-]{1,4000}\z/D', $payload) !== 1) {
            throw new DnsSecretUnsealException();
        }
    }

    /**
     * Reads a stored envelope.
     *
     * @throws DnsSecretUnsealException a malformed envelope
     */
    public static function fromEnvelope(string $envelope): self
    {
        $parts = explode('.', $envelope);
        if (strlen($envelope) > self::MAX_BYTES || count($parts) !== 3 || $parts[0] !== 'v1') {
            throw new DnsSecretUnsealException();
        }

        return new self($parts[1], $parts[2]);
    }

    /**
     * The blank envelope stored over a removed connection's token (ZGB-L3): well-formed, holds no secret, opens
     * nothing.
     */
    public static function removed(): self
    {
        return new self(self::REMOVED, self::REMOVED);
    }

    /**
     * The stored form.
     */
    public function envelope(): string
    {
        return 'v1.' . $this->keyId . '.' . $this->payload;
    }
}

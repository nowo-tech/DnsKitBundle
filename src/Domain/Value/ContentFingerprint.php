<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Value;

use function hash;

/**
 * `sha256:` + the hex SHA-256 of a record content (TXT in events and audit, Q-DNS-6): enough to tell whether two
 * values are equal, never the value.
 */
final readonly class ContentFingerprint
{
    /** The fingerprint text. */
    public string $value;

    /**
     * Fingerprints the content bytes.
     */
    public function __construct(string $content)
    {
        $this->value = 'sha256:' . hash('sha256', $content);
    }
}

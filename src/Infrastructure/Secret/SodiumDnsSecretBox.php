<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Secret;

use LogicException;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Exception\DnsSecretKeyUnavailableException;
use Nowo\DnsKitBundle\Domain\Exception\DnsSecretUnsealException;
use Nowo\DnsKitBundle\Domain\Port\DnsSecretBoxInterface;
use Nowo\DnsKitBundle\Domain\Value\DnsApiToken;
use Nowo\DnsKitBundle\Domain\Value\SealedSecret;
use Nowo\DnsKitBundle\Domain\Value\SecretContext;
use SensitiveParameter;

use function array_key_exists;
use function is_array;
use function is_string;
use function preg_match;
use function random_bytes;
use function rtrim;
use function sodium_crypto_aead_xchacha20poly1305_ietf_decrypt;
use function sodium_crypto_aead_xchacha20poly1305_ietf_encrypt;
use function sodium_memzero;
use function strlen;
use function substr;

use const SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES;
use const SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;

/**
 * The default {@see DnsSecretBoxInterface} (contract section 12.2, Q-DNS-2): XChaCha20-Poly1305 (libsodium) with a
 * random 24-byte nonce per seal and {@see SecretContext::aad()} as additional data, so a token copied to another
 * tenant or connection does not open. Keys come from `secrets.keys` (key id => 32 bytes, base64 in the environment
 * only, REQ-RUNTIME-004 rule 6); `secrets.current_key_id` seals and every listed key opens (rotation with
 * `nowo:dns-kit:secrets:rotate`). A key id that is not listed is {@see DnsSecretKeyUnavailableException}, never a bad
 * value. The payload is base64url of nonce ‖ ciphertext; plaintext copies are wiped after use; keys never appear in
 * dumps.
 */
final readonly class SodiumDnsSecretBox implements DnsSecretBoxInterface
{
    /**
     * @param array<string, string> $keys key id => 32 raw bytes
     * @param string $current the key id that seals
     *
     * @throws LogicException a key that is not 32 bytes, a bad or reserved (`removed`) key id, or a current key that is
     *                        not listed
     */
    public function __construct(#[SensitiveParameter] private array $keys, private string $current)
    {
        foreach ($keys as $id => $key) {
            if (preg_match(SealedSecret::KEY_ID_PATTERN, (string) $id) !== 1 || (string) $id === SealedSecret::REMOVED || !is_string($key) || strlen($key) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
                throw new LogicException('nowo_dns_kit.secrets.keys maps key ids (1-16 characters of a-z, 0-9, "_" or "-"; "removed" is reserved) to 32-byte keys (base64 in the environment).');
            }
        }
        if (!array_key_exists($current, $keys)) {
            throw new LogicException('nowo_dns_kit.secrets.current_key_id must be one of nowo_dns_kit.secrets.keys.');
        }
    }

    /**
     * The box of the configuration: key id => base64 (standard or url-safe) of 32 bytes, from the environment.
     *
     * @param array<array-key, mixed>|string|null $keys the decoded `secrets.keys` value
     *
     * @throws LogicException no key, a key that is not base64 of 32 bytes, or no current key id
     */
    public static function fromBase64(#[SensitiveParameter] array|string|null $keys, ?string $current): self
    {
        if (!is_array($keys) || $keys === [] || $current === null || $current === '') {
            throw new LogicException('nowo_dns_kit.secrets needs keys (key id => base64 of 32 bytes, from the environment) and current_key_id, or another secrets.box.');
        }
        $raw = [];
        foreach ($keys as $id => $key) {
            $decoded = is_string($key) ? Base64Url::decode(rtrim($key, '=')) : null;
            if ($decoded === null) {
                throw new LogicException('nowo_dns_kit.secrets.keys values are base64 of 32 random bytes.');
            }
            $raw[(string) $id] = $decoded;
        }

        return new self($raw, $current);
    }

    /**
     * {@inheritDoc}
     */
    public function seal(#[SensitiveParameter] string $plaintext, SecretContext $context): SealedSecret
    {
        $nonce  = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, $context->aad(), $nonce, $this->keys[$this->current]);
        sodium_memzero($plaintext);

        return new SealedSecret($this->current, Base64Url::encode($nonce . $cipher));
    }

    /**
     * {@inheritDoc}
     */
    public function unseal(SealedSecret $sealed, SecretContext $context): DnsApiToken
    {
        $key = $this->keys[$sealed->keyId] ?? throw new DnsSecretKeyUnavailableException($sealed->keyId);
        $raw = Base64Url::decode($sealed->payload);
        if ($raw === null || strlen($raw) <= SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES) {
            throw new DnsSecretUnsealException();
        }
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($raw, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES), $context->aad(), substr($raw, 0, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES), $key);
        if (!is_string($plain)) {
            throw new DnsSecretUnsealException();
        }

        try {
            return new DnsApiToken($plain);
        } catch (DnsKitException) {
            throw new DnsSecretUnsealException();
        } finally {
            sodium_memzero($plain);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function currentKeyId(): string
    {
        return $this->current;
    }

    /**
     * No key in dumps.
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['current' => $this->current, 'keys' => '[redacted]'];
    }
}

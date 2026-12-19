<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Bridge\DoctrineEncrypt;

use InvalidArgumentException;
use LogicException;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Exception\DnsSecretKeyUnavailableException;
use Nowo\DnsKitBundle\Domain\Exception\DnsSecretUnsealException;
use Nowo\DnsKitBundle\Domain\Exception\ExceptionClass;
use Nowo\DnsKitBundle\Domain\Port\DnsSecretBoxInterface;
use Nowo\DnsKitBundle\Domain\Value\DnsApiToken;
use Nowo\DnsKitBundle\Domain\Value\SealedSecret;
use Nowo\DnsKitBundle\Domain\Value\SecretContext;
use Nowo\DnsKitBundle\Infrastructure\Secret\Base64Url;
use Nowo\DoctrineEncryptBundle\Encryptors\EncryptorInterface;
use Nowo\DoctrineEncryptBundle\Encryptors\EncryptorRegistryInterface;
use Nowo\DoctrineEncryptBundle\Encryptors\MysqlAesEncryptor;
use SensitiveParameter;
use Throwable;

use function array_key_exists;
use function array_keys;
use function in_array;
use function preg_match;
use function sodium_memzero;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * {@see DnsSecretBoxInterface} on DoctrineEncryptBundle (Q-DNS-2: the house option, Beacon uses it; CrmKit 0.10 pattern): the
 * encryptor of the configured profile (the default one when null) encrypts `<context aad>\n<plaintext>`, as
 * InstanceSettings' `enc:v2` sealer does, so a value opens only for the context it was sealed for. Only the
 * authenticated Halite and Defuse encryptors are accepted (CrmKit audit ZAM-5; the kit's own definition is also checked at
 * container build); another encryptor class needs the explicit `$allowCustom` opt-in (a service the host
 * defines itself). A value that does not decrypt is {@see DnsSecretUnsealException}.
 *
 * Key rotation (CrmKit audit ZAM-D2): `$profile` seals under `$keyId`; `$previous` maps the key ids of values sealed
 * earlier to the DoctrineEncrypt profile that still opens them. Rotate by adding a DoctrineEncrypt profile with a new
 * key, sealing with it under a new key id, listing the old key id and profile in `$previous`, and running
 * `nowo:dns-kit:secrets:rotate` (CONFIGURATION, "Key rotation"). A key id that is not listed, an unknown profile or an
 * encryptor that fails for another reason than the value (a missing key file) is
 * {@see DnsSecretKeyUnavailableException}: never taken for a bad value, so no connection is marked invalid for it.
 * Select it with `nowo_dns_kit.secrets.box: Nowo\DnsKitBundle\Bridge\DoctrineEncrypt\DoctrineEncryptDnsSecretBox`
 * (`nowo_dns_kit.secrets.doctrine_encrypt` sets the profiles).
 */
final readonly class DoctrineEncryptDnsSecretBox implements DnsSecretBoxInterface
{
    /** Key id of the values this box seals unless another is configured. */
    public const KEY_ID = 'doctrine_encrypt';

    /** Separator between the context and the plaintext inside the encrypted payload. */
    private const SEPARATOR = "\n";

    /** The authenticated encryptors of DoctrineEncryptBundle. */
    public const AUTHENTICATED = ['Nowo\\DoctrineEncryptBundle\\Encryptors\\HaliteEncryptor', 'Nowo\\DoctrineEncryptBundle\\Encryptors\\DefuseEncryptor'];

    /**
     * What a value that does not decrypt throws once the key loaded (Halite, Defuse, DoctrineEncrypt, libsodium). Only (CrmKit audit ZAW-L1) the value failures: Halite's key errors (`InvalidKey`, `CannotPerformOperation`) and
     * every failure while the key loads are "key not available" (see {@see self::PROBE}). Defuse's
     * `BadFormatException` and the encoders' `RangeException` stay here: once the key loaded, they mean a malformed
     * ciphertext.
     */
    public const DECRYPTION_FAILURES = ['ParagonIE\\Halite\\Alerts\\InvalidMessage', 'ParagonIE\\Halite\\Alerts\\InvalidSignature', 'ParagonIE\\Halite\\Alerts\\InvalidDigestLength', 'ParagonIE\\Halite\\Alerts\\InvalidType', 'RangeException', 'Defuse\\Crypto\\Exception\\WrongKeyOrModifiedCiphertextException', 'Defuse\\Crypto\\Exception\\BadFormatException', 'Nowo\\DoctrineEncryptBundle\\Exception\\DecryptionFailedException', 'SodiumException'];

    /**
     * A constant, non-secret value encrypted after a decryption failed with a value failure (CrmKit audits ZAW-L1 and
     * ZAWF-I2): the encryptor loads its key there, in its own try, so a key that is missing, malformed or of the wrong
     * length is told apart from a value that does not decrypt. (A wrong but well-formed key still loads: it cannot be told apart from tampering, so the
     * key id must change whenever the profile does.).
     */
    private const PROBE = 'nowo-dns-kit|key-probe';

    /**
     * @param string|null $profile DoctrineEncrypt profile that seals (null: the default one)
     * @param bool $allowCustom accept an encryptor that is neither Halite nor Defuse (it must be authenticated)
     * @param string $keyId the key id stored with new seals (change it with the profile on each rotation)
     * @param array<string, string|null> $previous key id => DoctrineEncrypt profile (null: the default one) of values
     *                                             sealed before a rotation, which still open
     *
     * @throws LogicException a key id that is not 1-16 characters of a-z, 0-9, "_" or "-", the reserved `removed`, or
     *                        `$keyId` listed in `$previous`
     */
    public function __construct(private EncryptorRegistryInterface $registry, private ?string $profile = null, private bool $allowCustom = false, private string $keyId = self::KEY_ID, private array $previous = [])
    {
        foreach ([$keyId, ...array_keys($previous)] as $id) {
            if (preg_match(SealedSecret::KEY_ID_PATTERN, (string) $id) !== 1 || (string) $id === SealedSecret::REMOVED) {
                throw new LogicException('nowo_dns_kit: a DoctrineEncrypt secret box key id is 1-16 characters of a-z, 0-9, "_" or "-" ("removed" is reserved).');
            }
        }
        if (array_key_exists($keyId, $previous)) {
            throw new LogicException('nowo_dns_kit: the DoctrineEncrypt secret box key id "' . $keyId . '" that seals cannot also be a previous one.');
        }
    }

    /**
     * {@inheritDoc}
     *
     * @throws DnsSecretKeyUnavailableException the profile is unknown or its encryptor fails (a missing key)
     * @throws LogicException the profile's encryptor is not authenticated (Halite or Defuse without the opt-in)
     */
    public function seal(#[SensitiveParameter] string $plaintext, SecretContext $context): SealedSecret
    {
        $encryptor = $this->encryptor($this->profile, $this->keyId);

        try {
            $sealed = $encryptor->encrypt($context->aad() . self::SEPARATOR . $plaintext);
        } catch (Throwable) {
            throw new DnsSecretKeyUnavailableException($this->keyId);
        }

        return new SealedSecret($this->keyId, Base64Url::encode($sealed));
    }

    /**
     * {@inheritDoc}
     *
     * @throws DnsSecretUnsealException the value does not open (wrong key, tampering, another context)
     * @throws DnsSecretKeyUnavailableException the key id is not configured, or its profile is unknown or fails
     * @throws LogicException the profile's encryptor is not authenticated (Halite or Defuse without the opt-in)
     */
    public function unseal(SealedSecret $sealed, SecretContext $context): DnsApiToken
    {
        if ($sealed->keyId !== $this->keyId && !array_key_exists($sealed->keyId, $this->previous)) {
            throw new DnsSecretKeyUnavailableException($sealed->keyId);
        }
        $raw = Base64Url::decode($sealed->payload);
        if ($raw === null) {
            throw new DnsSecretUnsealException();
        }
        $encryptor = $this->encryptor($sealed->keyId === $this->keyId ? $this->profile : $this->previous[$sealed->keyId], $sealed->keyId);

        try {
            $payload = $encryptor->decrypt($raw);
        } catch (Throwable $e) {
            throw $this->failure($encryptor, $sealed->keyId, $e);
        }
        $prefix = $context->aad() . self::SEPARATOR;
        if (!str_starts_with($payload, $prefix) || strlen($payload) === strlen($prefix)) {
            throw new DnsSecretUnsealException();
        }

        $plain = substr($payload, strlen($prefix));
        sodium_memzero($payload);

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
        return $this->keyId;
    }

    /**
     * What a failed decryption means (CrmKit audit ZAW-L1): a value failure is {@see DnsSecretUnsealException} only when the key
     * loads on its own (the probe, run only after a failure: Defuse derives its key on every call, CrmKit audit ZAWF-I2);
     * anything else is {@see DnsSecretKeyUnavailableException}.
     */
    private function failure(EncryptorInterface $encryptor, string $keyId, Throwable $e): DnsSecretUnsealException|DnsSecretKeyUnavailableException
    {
        $value = false;
        foreach (self::DECRYPTION_FAILURES as $failure) {
            $value = $value || $e instanceof $failure;
        }
        if (!$value) {
            return new DnsSecretKeyUnavailableException($keyId);
        }

        try {
            $encryptor->encrypt(self::PROBE);
        } catch (Throwable) {
            return new DnsSecretKeyUnavailableException($keyId);
        }

        return new DnsSecretUnsealException();
    }

    /**
     * A profile's encryptor: Halite or Defuse (authenticated), or another class with the explicit opt-in; never the
     * unauthenticated MysqlAes one (a sealed value would be malleable).
     *
     * @throws DnsSecretKeyUnavailableException the profile is unknown
     */
    private function encryptor(?string $profile, string $keyId): EncryptorInterface
    {
        try {
            $encryptor = $profile === null ? $this->registry->getDefault() : $this->registry->get($profile);
        } catch (InvalidArgumentException) {
            throw new DnsSecretKeyUnavailableException($keyId);
        }
        if ($encryptor instanceof MysqlAesEncryptor || (!$this->allowCustom && !in_array($encryptor::class, self::AUTHENTICATED, true))) {
            throw new LogicException('nowo_dns_kit: the DoctrineEncrypt secret box needs an authenticated profile (Halite or Defuse), not ' . ExceptionClass::ofObject($encryptor) . '.');
        }

        return $encryptor;
    }
}

<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Unit\Infrastructure\Secret;

use Closure;
use InvalidArgumentException;
use LogicException;
use Nowo\DnsKitBundle\Bridge\DoctrineEncrypt\DoctrineEncryptDnsSecretBox;
use Nowo\DnsKitBundle\Domain\Exception\DnsSecretKeyUnavailableException;
use Nowo\DnsKitBundle\Domain\Exception\DnsSecretUnsealException;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\DnsApiToken;
use Nowo\DnsKitBundle\Domain\Value\SealedSecret;
use Nowo\DnsKitBundle\Domain\Value\SecretContext;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\DnsKitBundle\Infrastructure\Secret\Base64Url;
use Nowo\DnsKitBundle\Infrastructure\Secret\SodiumDnsSecretBox;
use Nowo\DnsKitBundle\Tests\Support\Tokens;
use Nowo\DoctrineEncryptBundle\Encryptors\EncryptorInterface;
use Nowo\DoctrineEncryptBundle\Encryptors\EncryptorRegistry;
use Nowo\DoctrineEncryptBundle\Encryptors\EncryptorRegistryInterface;
use Nowo\DoctrineEncryptBundle\Encryptors\HaliteEncryptor;
use Nowo\DoctrineEncryptBundle\Encryptors\MysqlAesEncryptor;
use ParagonIE\Halite\Alerts\CannotPerformOperation;
use ParagonIE\Halite\Alerts\InvalidKey;
use ParagonIE\Halite\Alerts\InvalidMessage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use Throwable;

use function base64_encode;
use function print_r;
use function random_bytes;
use function substr;
use function sys_get_temp_dir;

/**
 * The secret boxes (contract section 12.2, Q-DNS-2): AEAD bound to tenant and connection, rotation, key errors told
 * apart from bad values, and no key in dumps.
 */
final class SecretBoxesTest extends TestCase
{
    private SecretContext $context;

    private SecretContext $other;

    protected function setUp(): void
    {
        $id            = new ConnectionId('01936f2a-0000-7000-8000-000000000001');
        $this->context = new SecretContext(new TenantRef('acme'), $id);
        $this->other   = new SecretContext(new TenantRef('ACME'), $id);
    }

    #[Test]
    public function theSodiumBoxSealsBindsAndRotates(): void
    {
        $k1  = random_bytes(32);
        $k2  = random_bytes(32);
        $old = new SodiumDnsSecretBox(['k1' => $k1], 'k1');
        $new = SodiumDnsSecretBox::fromBase64(['k1' => base64_encode($k1), 'k2' => Base64Url::encode($k2)], 'k2');

        $sealed = $old->seal(Tokens::CANARY, $this->context);
        self::assertSame('k1', $sealed->keyId);
        self::assertStringNotContainsString('Q7xL', $sealed->payload);
        self::assertSame(Tokens::CANARY, $new->unseal($sealed, $this->context)->reveal(), 'old keys still open');
        self::assertSame('k2', $new->seal(Tokens::CANARY, $this->context)->keyId);
        self::assertSame('k2', $new->currentKeyId());
        self::assertSame(['current' => 'k1', 'keys' => '[redacted]'], $old->__debugInfo());
        self::assertStringNotContainsString(base64_encode($k1), print_r($old, true));

        foreach ([[$sealed, $this->other], [new SealedSecret('k1', 'AAAA'), $this->context], [new SealedSecret('k1', 'a'), $this->context], [new SealedSecret('k1', substr($sealed->payload, 0, -2) . 'AA'), $this->context]] as [$value, $context]) {
            try {
                $old->unseal($value, $context);
                self::fail('does not open');
            } catch (DnsSecretUnsealException) {
            }
        }
        // A sealed value that is not a token shape does not open either.
        try {
            $old->unseal($old->seal('short', $this->context), $this->context);
            self::fail('not a token');
        } catch (DnsSecretUnsealException) {
        }
        try {
            $old->unseal(new SealedSecret('k9', $sealed->payload), $this->context);
            self::fail('unknown key');
        } catch (DnsSecretKeyUnavailableException $e) {
            self::assertSame('k9', $e->keyId);
        }
        foreach ([
            static fn (): SodiumDnsSecretBox => new SodiumDnsSecretBox(['K1' => $k1], 'K1'),
            static fn (): SodiumDnsSecretBox => new SodiumDnsSecretBox(['k1' => 'short'], 'k1'),
            static fn (): SodiumDnsSecretBox => new SodiumDnsSecretBox(['k1' => $k1], 'k2'),
            static fn (): SodiumDnsSecretBox => SodiumDnsSecretBox::fromBase64([], 'k1'),
            static fn (): SodiumDnsSecretBox => SodiumDnsSecretBox::fromBase64('{}', 'k1'),
            static fn (): SodiumDnsSecretBox => SodiumDnsSecretBox::fromBase64(['k1' => base64_encode($k1)], null),
            static fn (): SodiumDnsSecretBox => SodiumDnsSecretBox::fromBase64(['k1' => '***'], 'k1'),
            static fn (): SodiumDnsSecretBox => SodiumDnsSecretBox::fromBase64(['k1' => 12], 'k1'),
        ] as $bad) {
            try {
                $bad();
                self::fail('refused');
            } catch (LogicException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertNull(Base64Url::decode('***'));
    }

    #[Test]
    public function theDoctrineEncryptBridge(): void
    {
        $custom = new class implements EncryptorInterface {
            public function encrypt(string $data): string
            {
                return 'C:' . $data;
            }

            public function decrypt(string $data): string
            {
                return substr($data, 2);
            }
        };
        $registry = new class($custom) implements EncryptorRegistryInterface {
            public function __construct(private EncryptorInterface $custom)
            {
            }

            public function get(string $name): EncryptorInterface
            {
                return match ($name) {
                    'aes'     => (new ReflectionClass(MysqlAesEncryptor::class))->newInstanceWithoutConstructor(),
                    'custom'  => $this->custom,
                    'missing' => throw new InvalidArgumentException('Unknown encryptor config "missing".'),
                    'broken'  => new class implements EncryptorInterface {
                        public function encrypt(string $data): string
                        {
                            throw new RuntimeException('The key file is missing.');
                        }

                        public function decrypt(string $data): string
                        {
                            return $data;
                        }
                    },
                    default => new HaliteEncryptor(sys_get_temp_dir() . '/nowo-dns-kit-tests-halite.key'),
                };
            }

            public function getDefault(): EncryptorInterface
            {
                return new HaliteEncryptor(sys_get_temp_dir() . '/nowo-dns-kit-tests-halite.key');
            }

            public function getDefaultName(): string
            {
                return 'default';
            }

            public function has(string $name): bool
            {
                return true;
            }

            public function getConfigNames(): array
            {
                return ['default'];
            }
        };
        $box    = new DoctrineEncryptDnsSecretBox($registry);
        $sealed = $box->seal(Tokens::CANARY, $this->context);
        self::assertSame([DoctrineEncryptDnsSecretBox::KEY_ID, DoctrineEncryptDnsSecretBox::KEY_ID], [$sealed->keyId, $box->currentKeyId()]);
        self::assertSame(Tokens::CANARY, $box->unseal($sealed, $this->context)->reveal());
        self::assertSame(Tokens::CANARY, (new DoctrineEncryptDnsSecretBox($registry, 'personal'))->unseal($sealed, $this->context)->reveal());
        $short = $box->seal('short', $this->context);
        foreach ([[$sealed, $this->other], [new SealedSecret(DoctrineEncryptDnsSecretBox::KEY_ID, 'A'), $this->context], [new SealedSecret(DoctrineEncryptDnsSecretBox::KEY_ID, Base64Url::encode('nope')), $this->context], [$short, $this->context]] as [$value, $ctx]) {
            try {
                $box->unseal($value, $ctx);
                self::fail('does not open');
            } catch (DnsSecretUnsealException) {
                self::addToAssertionCount(1);
            }
        }
        $customBox = new DoctrineEncryptDnsSecretBox($registry, 'custom', true);
        foreach ([[$customBox, new SealedSecret(DoctrineEncryptDnsSecretBox::KEY_ID, Base64Url::encode('C:' . $this->context->aad() . "\n"))], [$customBox, new SealedSecret(DoctrineEncryptDnsSecretBox::KEY_ID, Base64Url::encode('C:wrong'))]] as [$b, $v]) {
            try {
                $b->unseal($v, $this->context);
                self::fail('empty or other context');
            } catch (DnsSecretUnsealException) {
                self::addToAssertionCount(1);
            }
        }
        $ctx = $this->context;
        foreach ([
            static fn (): DnsApiToken => $box->unseal(new SealedSecret('k1', $sealed->payload), $ctx),
            static fn (): DnsApiToken => (new DoctrineEncryptDnsSecretBox($registry, 'missing'))->unseal($sealed, $ctx),
            static fn (): SealedSecret => (new DoctrineEncryptDnsSecretBox($registry, 'missing'))->seal('x', $ctx),
            static fn (): SealedSecret => (new DoctrineEncryptDnsSecretBox($registry, 'broken', true))->seal('x', $ctx),
        ] as $unavailable) {
            $this->expectUnavailable($unavailable);
        }
        self::assertSame(Tokens::CANARY, $customBox->unseal($customBox->seal(Tokens::CANARY, $this->context), $this->context)->reveal());
        foreach ([new DoctrineEncryptDnsSecretBox($registry, 'custom'), new DoctrineEncryptDnsSecretBox($registry, 'aes', true)] as $refused) {
            try {
                $refused->seal('x', $this->context);
                self::fail('refused');
            } catch (LogicException $e) {
                self::assertStringNotContainsString("\0", $e->getMessage(), 'ZMZ-I3: no NUL byte or file path from an anonymous class');
            }
        }
        $failing = static fn (?Throwable $load, ?Throwable $value): EncryptorInterface => new class($load, $value) implements EncryptorInterface {
            public function __construct(private ?Throwable $load, private ?Throwable $value)
            {
            }

            public function encrypt(string $data): string
            {
                return $this->load instanceof Throwable ? throw $this->load : 'E:' . $data;
            }

            public function decrypt(string $data): string
            {
                if ($this->load instanceof Throwable) {
                    throw $this->load;
                }

                return $this->value instanceof Throwable ? throw $this->value : substr($data, 2);
            }
        };
        foreach ([[new InvalidKey('wrong length'), null], [new CannotPerformOperation('unreadable'), null], [null, new InvalidMessage('tampered')], [null, new RuntimeException('other')]] as [$load, $value]) {
            $faulty = new DoctrineEncryptDnsSecretBox(new EncryptorRegistry(['default' => $failing($load, $value)]), null, true);
            try {
                $faulty->unseal($sealed, $this->context);
                self::fail('refused');
            } catch (DnsSecretKeyUnavailableException) {
                self::assertTrue($load instanceof Throwable || $value instanceof RuntimeException, 'a key error');
            } catch (DnsSecretUnsealException) {
                self::assertNull($load, 'a value error');
            }
        }
        // A value failure whose key probe also fails is a key problem, never a bad value.
        $probeFails = new class implements EncryptorInterface {
            public function encrypt(string $data): string
            {
                throw new RuntimeException('key file gone');
            }

            public function decrypt(string $data): string
            {
                throw new InvalidMessage('tampered');
            }
        };
        $this->expectUnavailable(static fn (): DnsApiToken => (new DoctrineEncryptDnsSecretBox(new EncryptorRegistry(['default' => $probeFails]), null, true))->unseal($sealed, $ctx));
        $rotated = new DoctrineEncryptDnsSecretBox($registry, 'dns_2026', false, 'de2026', [DoctrineEncryptDnsSecretBox::KEY_ID => null]);
        self::assertSame(Tokens::CANARY, $rotated->unseal($sealed, $this->context)->reveal());
        self::assertSame(['de2026', 'de2026'], [$rotated->seal(Tokens::CANARY, $this->context)->keyId, $rotated->currentKeyId()]);
        foreach ([static fn (): DoctrineEncryptDnsSecretBox => new DoctrineEncryptDnsSecretBox($registry, null, false, 'BAD'), static fn (): DoctrineEncryptDnsSecretBox => new DoctrineEncryptDnsSecretBox($registry, null, false, 'de2026', ['de2026' => 'old'])] as $bad) {
            try {
                $bad();
                self::fail('refused');
            } catch (LogicException) {
                self::addToAssertionCount(1);
            }
        }
    }

    private function expectUnavailable(Closure $call): void
    {
        try {
            $call();
            self::fail('the key is not available');
        } catch (DnsSecretKeyUnavailableException) {
            self::addToAssertionCount(1);
        }
    }
}

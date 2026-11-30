<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Support;

use Nowo\DoctrineEncryptBundle\Encryptors\EncryptorInterface;
use Nowo\DoctrineEncryptBundle\Encryptors\EncryptorRegistryInterface;
use Nowo\DoctrineEncryptBundle\Encryptors\HaliteEncryptor;

use function sys_get_temp_dir;

/**
 * A DoctrineEncrypt registry whose every profile is Halite on a key generated in the temporary directory at runtime
 * (never a real key).
 */
final class HaliteRegistry implements EncryptorRegistryInterface
{
    public function get(string $name): EncryptorInterface
    {
        return $this->getDefault();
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
}

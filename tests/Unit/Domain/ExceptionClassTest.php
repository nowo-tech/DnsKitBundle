<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Unit\Domain;

use LogicException;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use Nowo\DnsKitBundle\Domain\Exception\ExceptionClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;

use function str_contains;

/**
 * ZMY-I2 (0.3.2): the class name the kit logs and stores never carries an anonymous class's NUL byte and file path.
 */
final class ExceptionClassTest extends TestCase
{
    #[Test]
    public function aNamedClassIsKeptAndAnAnonymousOneIsCutAtTheNulByte(): void
    {
        self::assertSame(DnsValidationException::class, ExceptionClass::of(new DnsValidationException('x')));

        $anonymous = new class('x') extends LogicException {};
        self::assertTrue(str_contains($anonymous::class, "\0"), 'PHP names it with a NUL byte and the file path');
        self::assertSame('LogicException@anonymous', ExceptionClass::of($anonymous));
    }

    #[Test]
    public function anyObjectIsCutAtTheNulByte(): void
    {
        self::assertSame(self::class, ExceptionClass::ofObject($this));
        self::assertSame('stdClass@anonymous', ExceptionClass::ofObject(new class extends stdClass {}));
    }
}

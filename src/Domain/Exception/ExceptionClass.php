<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Exception;

use Throwable;

use function strstr;

/**
 * The class name of an exception as the kit logs and stores it (`exception_class`, 0.3.2, ZMY-I2). PHP names an
 * anonymous class `Parent@anonymous`, a NUL byte, then the defining file path and line; everything from the NUL byte
 * on is dropped, so no file path reaches a log line or `last_error_detail`.
 */
final class ExceptionClass
{
    /**
     * The class of `$exception`, cut at the first NUL byte.
     */
    public static function of(Throwable $exception): string
    {
        $class = $exception::class;
        $cut   = strstr($class, "\0", true);

        return $cut === false ? $class : $cut;
    }
}

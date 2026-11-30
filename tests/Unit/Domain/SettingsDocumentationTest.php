<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Unit\Domain;

use Nowo\DnsKitBundle\Domain\Settings\DnsKitSettings;
use Nowo\DnsKitBundle\Domain\Settings\SettingDefinition;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_keys;
use function array_map;
use function dirname;
use function file_get_contents;
use function preg_match;
use function preg_match_all;
use function sort;
use function str_contains;

use const PREG_SET_ORDER;

/**
 * REQ-RUNTIME-004 rule 5: the settings table of docs/CONFIGURATION.md and DnsKitSettings::definitions() list the same
 * settings, with the same env-only and secret marks.
 */
final class SettingsDocumentationTest extends TestCase
{
    #[Test]
    public function theDocumentedTableMatchesTheCode(): void
    {
        $doc = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/CONFIGURATION.md');
        self::assertSame(1, preg_match('/## Settings table \(REQ-RUNTIME-004\)(.*?)\n## /s', $doc, $section));
        preg_match_all('/^\| `([a-z_.]+)` \| [^|]+ \| [^|]+ \| (no|\*\*yes\*\*) \| ([^|]+) \|$/m', $section[1], $rows, PREG_SET_ORDER);
        $documented = [];
        foreach ($rows as $row) {
            $documented[$row[1]] = [$row[2] !== 'no', str_contains($row[3], 'env-only')];
        }
        $code = [];
        foreach (DnsKitSettings::definitions() as $definition) {
            $code[$definition->key] = [$definition->secret, $definition->envOnly];
        }
        $keys    = array_map(static fn (SettingDefinition $d): string => $d->key, DnsKitSettings::definitions());
        $docKeys = array_keys($documented);
        sort($keys);
        sort($docKeys);
        self::assertSame($keys, $docKeys);
        foreach ($code as $key => $marks) {
            self::assertSame($marks, $documented[$key], $key);
        }
    }
}

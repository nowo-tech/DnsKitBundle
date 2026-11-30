<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Unit\Application;

use Nowo\DnsKitBundle\Application\ProviderRegistry;
use Nowo\DnsKitBundle\Application\RecordRules;
use Nowo\DnsKitBundle\Domain\Dto\DnsRecord;
use Nowo\DnsKitBundle\Domain\Dto\ProviderCapabilities;
use Nowo\DnsKitBundle\Domain\Dto\RecordInput;
use Nowo\DnsKitBundle\Domain\Dto\RecordPatch;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use Nowo\DnsKitBundle\Domain\Port\DnsProviderInterface;
use Nowo\DnsKitBundle\Domain\Value\Priority;
use Nowo\DnsKitBundle\Domain\Value\ProviderKey;
use Nowo\DnsKitBundle\Domain\Value\ProviderRecordId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\RecordContent;
use Nowo\DnsKitBundle\Domain\Value\RecordName;
use Nowo\DnsKitBundle\Domain\Value\Ttl;
use Nowo\DnsKitBundle\Domain\Value\ZoneName;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The record rules and the provider registry.
 */
final class ApplicationTest extends TestCase
{
    #[Test]
    public function theRegistryPicksCloudflareOrTheFirst(): void
    {
        $other = $this->createStub(DnsProviderInterface::class);
        $other->method('key')->willReturn(new ProviderKey('route53'));
        $cloudflare = $this->createStub(DnsProviderInterface::class);
        $cloudflare->method('key')->willReturn(new ProviderKey('cloudflare'));
        self::assertSame('cloudflare', (new ProviderRegistry([$other, $cloudflare]))->defaultKey()->value);
        self::assertSame('route53', (new ProviderRegistry([$other]))->defaultKey()->value);
        self::assertSame(['route53'], (new ProviderRegistry([$other, $other]))->keys());
        foreach ([static fn (): ProviderKey => (new ProviderRegistry([]))->defaultKey(), static fn (): DnsProviderInterface => (new ProviderRegistry([$other]))->get(new ProviderKey('nope'))] as $call) {
            try {
                $call();
                self::fail('unknown');
            } catch (DnsValidationException $e) {
                self::assertSame('provider_unknown', $e->reason);
            }
        }
    }

    #[Test]
    public function recordRulesFollowTheCapabilities(): void
    {
        $noProxy = new ProviderCapabilities(false, 300, [RecordType::A, RecordType::TXT, RecordType::MX], 50, 100);
        $zone    = new ZoneName('example.com');
        RecordRules::input(new RecordInput(new RecordName('www.example.com'), RecordContent::of(RecordType::A, '192.0.2.1'), new Ttl(300)), $noProxy, $zone);
        $refusals = [
            [new RecordInput(new RecordName('www.example.com'), RecordContent::of(RecordType::CNAME, 'a.example.com'), new Ttl(1)), 'type_unsupported'],
            [new RecordInput(new RecordName('www.example.com'), RecordContent::of(RecordType::A, '192.0.2.1'), new Ttl(60)), 'ttl_out_of_range'],
            [new RecordInput(new RecordName('www.example.com'), RecordContent::of(RecordType::A, '192.0.2.1'), new Ttl(1), true), 'proxied_not_allowed'],
            [new RecordInput(new RecordName('www.example.com'), RecordContent::of(RecordType::TXT, 'x'), new Ttl(1), null, null, "bad\x07comment"), 'comment_invalid'],
            [new RecordInput(new RecordName('example.com'), RecordContent::of(RecordType::MX, 'mx.example.com'), new Ttl(1)), 'priority_required'],
        ];
        foreach ($refusals as [$input, $reason]) {
            try {
                RecordRules::input($input, $noProxy, $zone);
                self::fail($reason);
            } catch (DnsValidationException $e) {
                self::assertSame($reason, $e->reason);
            }
        }

        $caps    = new ProviderCapabilities(true, 60, RecordType::cases(), 50, 100);
        $current = new DnsRecord(new ProviderRecordId('r'), new ProviderZoneId('z'), RecordType::TXT, new RecordName('example.com'), RecordContent::of(RecordType::TXT, 'x'), new Ttl(1), null, false, null);
        RecordRules::patch(new RecordPatch(comment: 'ok'), $current, $caps);
        foreach ([
            [new RecordPatch(), 'patch_empty'],
            [new RecordPatch(RecordContent::of(RecordType::A, '192.0.2.1')), 'type_immutable'],
            [new RecordPatch(ttl: new Ttl(30)), 'ttl_out_of_range'],
            [new RecordPatch(proxied: true), 'proxied_not_allowed'],
            [new RecordPatch(priority: new Priority(1)), 'priority_not_allowed'],
        ] as [$patch, $reason]) {
            try {
                RecordRules::patch($patch, $current, $caps);
                self::fail($reason);
            } catch (DnsValidationException $e) {
                self::assertSame($reason, $e->reason);
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Unit\Domain;

use LogicException;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;
use Nowo\DnsKitBundle\Domain\Exception\DnsSecretUnsealException;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\ConnectionLabel;
use Nowo\DnsKitBundle\Domain\Value\ContentFingerprint;
use Nowo\DnsKitBundle\Domain\Value\DnsApiToken;
use Nowo\DnsKitBundle\Domain\Value\IdempotencyKey;
use Nowo\DnsKitBundle\Domain\Value\Priority;
use Nowo\DnsKitBundle\Domain\Value\ProviderAccountId;
use Nowo\DnsKitBundle\Domain\Value\ProviderKey;
use Nowo\DnsKitBundle\Domain\Value\ProviderRecordId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\RecordContent;
use Nowo\DnsKitBundle\Domain\Value\RecordName;
use Nowo\DnsKitBundle\Domain\Value\SealedSecret;
use Nowo\DnsKitBundle\Domain\Value\SecretContext;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\DnsKitBundle\Domain\Value\Ttl;
use Nowo\DnsKitBundle\Domain\Value\ZoneName;
use Nowo\DnsKitBundle\Tests\Support\Tokens;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;

use function hash;
use function json_encode;
use function ob_get_clean;
use function ob_start;
use function print_r;
use function serialize;
use function str_repeat;
use function substr;
use function var_dump;
use function var_export;

/**
 * The value objects (contract section 5.1): anchored rules (`/D`, trailing newline, look-alikes, ZWSP, IDN), exact
 * equality, and the token's redaction in every dump path.
 */
final class ValueObjectsTest extends TestCase
{
    /**
     * @return iterable<string, array{callable(): mixed, class-string<DnsKitException>}>
     */
    public static function refused(): iterable
    {
        yield 'actor space' => [static fn (): ActorRef => new ActorRef('a b'), DnsValidationException::class];
        yield 'actor newline' => [static fn (): ActorRef => new ActorRef("alice\n"), DnsValidationException::class];
        yield 'connection id' => [static fn (): ConnectionId => new ConnectionId('01936f2a-0000-4000-8000-000000000001'), DnsNotFoundException::class];
        yield 'connection id upper' => [static fn (): ConnectionId => new ConnectionId('01936F2A-0000-7000-8000-000000000001'), DnsNotFoundException::class];
        yield 'provider key' => [static fn (): ProviderKey => new ProviderKey('Cloudflare'), DnsValidationException::class];
        yield 'account id slash' => [static fn (): ProviderAccountId => new ProviderAccountId('a/b'), DnsNotFoundException::class];
        yield 'record id dot' => [static fn (): ProviderRecordId => new ProviderRecordId('..'), DnsNotFoundException::class];
        yield 'zone id newline' => [static fn (): ProviderZoneId => new ProviderZoneId("abc\n"), DnsNotFoundException::class];
        yield 'label empty' => [static fn (): ConnectionLabel => new ConnectionLabel('   '), DnsValidationException::class];
        yield 'label too long' => [static fn (): ConnectionLabel => new ConnectionLabel(str_repeat('é', 81)), DnsValidationException::class];
        yield 'label bidi' => [static fn (): ConnectionLabel => new ConnectionLabel("Main\u{202E}"), DnsValidationException::class];
        yield 'label bad utf8' => [static fn (): ConnectionLabel => new ConnectionLabel("\xC3\x28"), DnsValidationException::class];
        yield 'token short' => [static fn (): DnsApiToken => new DnsApiToken('short'), DnsValidationException::class];
        yield 'token space' => [static fn (): DnsApiToken => new DnsApiToken('aaaaaaaaaa aaaaaaaaaaaaaaaa'), DnsValidationException::class];
        yield 'token newline' => [static fn (): DnsApiToken => new DnsApiToken(str_repeat('a', 30) . "\n"), DnsValidationException::class];
        yield 'zone one label' => [static fn (): ZoneName => new ZoneName('localhost'), DnsValidationException::class];
        yield 'zone empty label' => [static fn (): ZoneName => new ZoneName('a..com'), DnsValidationException::class];
        yield 'zone hyphen' => [static fn (): ZoneName => new ZoneName('-a.com'), DnsValidationException::class];
        yield 'zone zwsp' => [static fn (): ZoneName => new ZoneName("ex\u{200B}ample.com"), DnsValidationException::class];
        yield 'zone space' => [static fn (): ZoneName => new ZoneName('exa mple.com'), DnsValidationException::class];
        yield 'zone underscore' => [static fn (): ZoneName => new ZoneName('_x.example.com'), DnsValidationException::class];
        yield 'zone too long' => [static fn (): ZoneName => new ZoneName(str_repeat('a.', 127) . 'com'), DnsValidationException::class];
        yield 'zone bad idn' => [static fn (): ZoneName => new ZoneName("\u{2488}.com"), DnsValidationException::class];
        yield 'zone empty' => [static fn (): ZoneName => new ZoneName(''), DnsValidationException::class];
        yield 'record one label' => [static fn (): RecordName => new RecordName('localhost'), DnsValidationException::class];
        yield 'record mid wildcard' => [static fn (): RecordName => new RecordName('a.*.example.com'), DnsValidationException::class];
        yield 'record too long' => [static fn (): RecordName => new RecordName(str_repeat('a.', 127) . 'com'), DnsValidationException::class];
        yield 'record invalid' => [static fn (): RecordName => new RecordName('a b.example.com'), DnsValidationException::class];
        yield 'record in zone bad' => [static fn (): RecordName => RecordName::inZone("a\nb", new ZoneName('example.com')), DnsValidationException::class];
        yield 'record outside' => [static fn (): RecordName => RecordName::inZone('www.other.org.', new ZoneName('example.com')), DnsValidationException::class];
        yield 'ttl low' => [static fn (): Ttl => new Ttl(29), DnsValidationException::class];
        yield 'ttl high' => [static fn (): Ttl => new Ttl(86401), DnsValidationException::class];
        yield 'priority' => [static fn (): Priority => new Priority(65536), DnsValidationException::class];
        yield 'idempotency' => [static fn (): IdempotencyKey => new IdempotencyKey('short'), DnsValidationException::class];
        yield 'sealed key id' => [static fn (): SealedSecret => new SealedSecret('K1', 'abc'), DnsSecretUnsealException::class];
        yield 'sealed payload' => [static fn (): SealedSecret => new SealedSecret('k1', 'a+b'), DnsSecretUnsealException::class];
        yield 'envelope parts' => [static fn (): SealedSecret => SealedSecret::fromEnvelope('v1.k1'), DnsSecretUnsealException::class];
        yield 'envelope version' => [static fn (): SealedSecret => SealedSecret::fromEnvelope('v2.k1.abc'), DnsSecretUnsealException::class];
        yield 'envelope too long' => [static fn (): SealedSecret => SealedSecret::fromEnvelope('v1.k1.' . str_repeat('a', 4100)), DnsSecretUnsealException::class];
    }

    /**
     * @param callable(): mixed $build
     * @param class-string<DnsKitException> $class
     */
    #[Test]
    #[DataProvider('refused')]
    public function invalidValuesAreRefused(callable $build, string $class): void
    {
        $this->expectException($class);
        $build();
    }

    #[Test]
    public function validValuesNormaliseAndCompareExactly(): void
    {
        self::assertTrue((new ActorRef('u-1'))->equals(new ActorRef('u-1')));
        self::assertFalse((new ActorRef('u-1'))->equals(new ActorRef('U-1')));
        $id = new ConnectionId('01936f2a-0000-7000-8000-000000000001');
        self::assertTrue($id->equals(new ConnectionId('01936f2a-0000-7000-8000-000000000001')));
        self::assertTrue((new ProviderZoneId('z1'))->equals(new ProviderZoneId('z1')));
        self::assertTrue((new ProviderRecordId('r1'))->equals(new ProviderRecordId('r1')));
        self::assertTrue((new ProviderAccountId('a1'))->equals(new ProviderAccountId('a1')));
        self::assertSame('cloudflare', (new ProviderKey('cloudflare'))->value);

        $label = new ConnectionLabel("  Cafe\u{0301} Main ");
        self::assertSame("Caf\u{00E9} Main", $label->value);
        self::assertSame("caf\u{00E9} main", $label->key());

        $zone = new ZoneName('MÜNCHEN.de.');
        self::assertSame('xn--mnchen-3ya.de', $zone->value);
        self::assertSame('münchen.de', $zone->unicode());
        self::assertSame('example.com', (new ZoneName('example.com'))->unicode());
        self::assertTrue($zone->equals(new ZoneName('xn--mnchen-3ya.de')));
        self::assertSame('straße.de', (new ZoneName('straße.de'))->unicode(), 'UTS #46 non-transitional keeps ß');

        self::assertSame('example.com', RecordName::inZone('@', new ZoneName('example.com'))->value);
        self::assertSame('example.com', RecordName::inZone('', new ZoneName('example.com'))->value);
        self::assertSame('www.example.com', RecordName::inZone('WWW', new ZoneName('example.com'))->value);
        self::assertSame('www.example.com', RecordName::inZone('www.example.com', new ZoneName('example.com'))->value);
        self::assertSame('www.example.com', RecordName::inZone('www.example.com.', new ZoneName('example.com'))->value);
        self::assertSame('*.example.com', RecordName::inZone('*', new ZoneName('example.com'))->value);
        self::assertTrue((new RecordName('_sip._tcp.example.com'))->isServiceName());
        self::assertFalse((new RecordName('sip._tcp.example.com'))->isServiceName());
        self::assertSame('example.com', (new RecordName('www.example.com'))->parent());

        self::assertTrue((new Ttl(1))->isAutomatic());
        self::assertFalse((new Ttl(60))->isAutomatic());
        self::assertSame(10, (new Priority(10))->value);
        self::assertSame('dialog:1.a_b-c', (new IdempotencyKey('dialog:1.a_b-c'))->value);
        self::assertSame('sha256:' . hash('sha256', 'x'), (new ContentFingerprint('x'))->value);

        $context = new SecretContext(new TenantRef('acme'), $id);
        self::assertSame('nowo-dns-kit|v1|dns.token|acme|' . $id->value, $context->aad());
        $sealed = SealedSecret::fromEnvelope('v1.k1.abc_-');
        self::assertSame(['k1', 'abc_-', 'v1.k1.abc_-'], [$sealed->keyId, $sealed->payload, $sealed->envelope()]);
    }

    #[Test]
    public function recordContentIsValidatedPerType(): void
    {
        self::assertSame('192.0.2.1', RecordContent::of(RecordType::A, '192.0.2.1')->value);
        self::assertSame('2001:db8::1', RecordContent::of(RecordType::AAAA, '2001:0db8:0000:0000:0000:0000:0000:0001')->value);
        self::assertSame('example.com', RecordContent::of(RecordType::CNAME, 'Example.COM.')->value);
        self::assertSame('mail.example.com', RecordContent::of(RecordType::MX, 'mail.example.com')->value);
        $txt = RecordContent::of(RecordType::TXT, 'v=spf1 include:_spf.example.com ~all');
        self::assertTrue($txt->isSensitive());
        $caa = RecordContent::of(RecordType::CAA, '0 issue "letsencrypt.org"');
        self::assertSame(['0 issue "letsencrypt.org"', ['flags' => 0, 'tag' => 'issue', 'value' => 'letsencrypt.org']], [$caa->value, $caa->data]);
        self::assertTrue($caa->equals(RecordContent::caaOf(0, 'issue', 'letsencrypt.org')));
        self::assertSame('128 iodef "mailto:sec@example.com"', RecordContent::of(RecordType::CAA, '128 iodef mailto:sec@example.com')->value);
        $srv = RecordContent::srvOf(5, 5060, 'sip.example.com');
        self::assertSame(['5 5060 sip.example.com', ['weight' => 5, 'port' => 5060, 'target' => 'sip.example.com']], [$srv->value, $srv->data]);
        self::assertFalse($srv->isSensitive());
        self::assertFalse($srv->equals($caa));

        foreach ([
            [RecordType::A, '192.0.2.01'], [RecordType::A, '::1'], [RecordType::AAAA, '192.0.2.1'], [RecordType::CNAME, 'a b'], [RecordType::CNAME, str_repeat('a.', 130) . 'com'],
            [RecordType::MX, '-bad-.example.com'], [RecordType::TXT, ''], [RecordType::TXT, "a\x01b"], [RecordType::TXT, str_repeat('x', 2049)], [RecordType::TXT, "\xC3\x28"],
            [RecordType::TXT, str_repeat('x', 4097)], [RecordType::CAA, '256 issue "x"'], [RecordType::CAA, '0 bad "x"'], [RecordType::CAA, '0 issue ""'], [RecordType::CAA, '0 issue "a"b"'],
            [RecordType::SRV, '1 2'], [RecordType::SRV, 'a 2 host.example.com'], [RecordType::SRV, '1 b host.example.com'], [RecordType::SRV, '70000 1 host.example.com'], [RecordType::SRV, '1 2 a..b'],
        ] as [$type, $text]) {
            try {
                RecordContent::of($type, $text);
                self::fail($type->value . ' ' . $text);
            } catch (DnsValidationException $e) {
                self::assertSame('content_invalid', $e->reason);
            }
        }
    }

    #[Test]
    public function theTokenIsRedactedEverywhere(): void
    {
        $token = new DnsApiToken(Tokens::CANARY);
        self::assertSame(Tokens::CANARY, $token->reveal());
        self::assertSame('ZiV', substr($token->last4(), 1));
        ob_start();
        var_dump($token);
        $dumps = ob_get_clean() . print_r($token, true) . var_export($token, true) . json_encode($token) . $token . print_r((array) $token, true);
        $dumps .= (string) (new CliDumper())->dump((new VarCloner())->cloneVar($token), true);
        self::assertStringNotContainsString(Tokens::CANARY, $dumps);
        self::assertSame(['value' => '[redacted]'], $token->__debugInfo());
        foreach ([static fn (): DnsApiToken => clone $token, static fn (): string => serialize($token), static fn () => $token->__unserialize([])] as $refused) {
            try {
                $refused();
                self::fail('refused');
            } catch (LogicException) {
                self::addToAssertionCount(1);
            }
        }
        try {
            new DnsApiToken(str_repeat('0123456789abcdef', 2) . '01234');
            self::fail('global key');
        } catch (DnsValidationException $e) {
            self::assertSame('token_global_key', $e->reason);
            self::assertSame('error.reason.token_global_key', $e->translationKey());
        }
    }
}

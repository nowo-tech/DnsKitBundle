<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Testing;

use Nowo\DnsKitBundle\Domain\Dto\CreatedZone;
use Nowo\DnsKitBundle\Domain\Dto\DnsRecord;
use Nowo\DnsKitBundle\Domain\Dto\ProviderAccount;
use Nowo\DnsKitBundle\Domain\Dto\RecordInput;
use Nowo\DnsKitBundle\Domain\Dto\RecordPatch;
use Nowo\DnsKitBundle\Domain\Enum\DnsScope;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Enum\TokenStatus;
use Nowo\DnsKitBundle\Domain\Exception\DnsAlreadyExistsException;
use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use Nowo\DnsKitBundle\Domain\Port\DnsProviderInterface;
use Nowo\DnsKitBundle\Domain\Value\DnsApiToken;
use Nowo\DnsKitBundle\Domain\Value\ProviderAccountId;
use Nowo\DnsKitBundle\Domain\Value\ProviderRecordId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\RecordContent;
use Nowo\DnsKitBundle\Domain\Value\RecordName;
use Nowo\DnsKitBundle\Domain\Value\Ttl;
use Nowo\DnsKitBundle\Domain\Value\ZoneName;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

use function array_map;

/**
 * The provider conformance suite (contract section 7.1, Q-DNS-5), shipped so a later adapter proves the same
 * behaviour as the Cloudflare one: extend it, return a provider wired to a sandbox (or a recorded / in-memory API),
 * and the hooks below. It checks the capabilities, that a refused token is Invalid without an exception, the account
 * list, the whole zone and record lifecycle with the idempotency signals (`DNS_007` for "already exists", `DNS_002`
 * for "already gone" or a foreign id), and that bad cursors are refused before any call.
 *
 * phpunit/phpunit is a dev dependency of the host (suggested by the bundle).
 */
abstract class DnsProviderContractTestCase extends TestCase
{
    /**
     * The provider under test (fresh state per test).
     */
    abstract protected function createProvider(): DnsProviderInterface;

    /**
     * An active token with every scope on {@see self::account()}.
     */
    abstract protected function validToken(): DnsApiToken;

    /**
     * A token the provider refuses.
     */
    abstract protected function invalidToken(): DnsApiToken;

    /**
     * The account zones are created in.
     */
    abstract protected function account(): ProviderAccountId;

    /**
     * A zone name that does not exist yet.
     */
    protected function zoneName(): ZoneName
    {
        return new ZoneName('contract-kit-example.com');
    }

    /**
     * A zone id that is not the token's.
     */
    protected function foreignZoneId(): ProviderZoneId
    {
        return new ProviderZoneId('0123456789abcdef0123456789abcdef');
    }

    /**
     * The capabilities are usable.
     */
    #[Test]
    public function capabilitiesAreSane(): void
    {
        $capabilities = $this->createProvider()->capabilities();

        self::assertGreaterThanOrEqual(1, $capabilities->minTtl);
        self::assertLessThanOrEqual(Ttl::MAX, $capabilities->minTtl);
        self::assertNotEmpty($capabilities->recordTypes);
        self::assertGreaterThan(0, $capabilities->maxPerPageZones);
        self::assertGreaterThan(0, $capabilities->maxPerPageRecords);
    }

    /**
     * A refused token is Invalid, without an exception.
     */
    #[Test]
    public function refusedTokenIsInvalid(): void
    {
        self::assertSame(TokenStatus::Invalid, $this->createProvider()->verifyToken($this->invalidToken())->status);
    }

    /**
     * A valid token is Active, with a state for every scope, and sees the account.
     */
    #[Test]
    public function validTokenIsActiveAndSeesTheAccount(): void
    {
        $provider = $this->createProvider();
        $check    = $provider->verifyToken($this->validToken());

        self::assertSame(TokenStatus::Active, $check->status);
        foreach (DnsScope::cases() as $scope) {
            self::assertArrayHasKey($scope->value, $check->scopes);
        }
        self::assertContains($this->account()->value, array_map(static fn (ProviderAccount $a): string => $a->id->value, $provider->listAccounts($this->validToken())));
    }

    /**
     * Zones: create, find, list, "already exists", delete, "already gone".
     */
    #[Test]
    public function zoneLifecycle(): void
    {
        $provider = $this->createProvider();
        $token    = $this->validToken();
        $created  = $provider->createZone($token, $this->account(), $this->zoneName());

        self::assertTrue($created->zone->name->equals($this->zoneName()));
        self::assertSame($created->zone->id->value, $provider->findZoneByName($token, $this->zoneName())?->id->value);
        self::assertSame($created->zone->id->value, $provider->findZone($token, $created->zone->id)?->id->value);
        self::assertContains($created->zone->id->value, array_map(static fn (\Nowo\DnsKitBundle\Domain\Dto\Zone|DnsRecord $z): string => $z->id->value, $provider->listZones($token)->items));
        self::assertSame($created->zone->id->value, $provider->zoneDetails($token, $created->zone)->zone->id->value);

        self::assertInstanceOf(DnsAlreadyExistsException::class, self::thrown(fn (): CreatedZone => $provider->createZone($token, $this->account(), $this->zoneName())), 'A second create of the same zone must be DNS_007.');

        $provider->deleteZone($token, $created->zone->id);
        self::assertNull($provider->findZone($token, $created->zone->id));
        $this->expectException(DnsNotFoundException::class);
        $provider->deleteZone($token, $created->zone->id);
    }

    /**
     * Records: create, find, update, "already exists", delete, "already gone".
     */
    #[Test]
    public function recordLifecycle(): void
    {
        $provider = $this->createProvider();
        $token    = $this->validToken();
        $zone     = $provider->createZone($token, $this->account(), $this->zoneName())->zone;
        $input    = new RecordInput(RecordName::inZone('www', $zone->name), RecordContent::of(RecordType::A, '192.0.2.10'), new Ttl(Ttl::AUTOMATIC), false);
        $record   = $provider->createRecord($token, $zone->id, $input);

        self::assertSame('www.' . $zone->name->value, $record->name->value);
        self::assertSame($record->id->value, $provider->findRecord($token, $zone->id, $record->id)?->id->value);
        self::assertCount(1, $provider->findRecords($token, $zone->id, RecordType::A, $input->name));
        self::assertContains($record->id->value, array_map(static fn (\Nowo\DnsKitBundle\Domain\Dto\Zone|DnsRecord $r): string => $r->id->value, $provider->listRecords($token, $zone->id)->items));

        $updated = $provider->updateRecord($token, $zone->id, $record->id, new RecordPatch(ttl: new Ttl(3600)));
        self::assertSame(3600, $updated->ttl->seconds);

        self::assertInstanceOf(DnsAlreadyExistsException::class, self::thrown(static fn (): DnsRecord => $provider->createRecord($token, $zone->id, $input)), 'An identical record must be DNS_007.');

        $provider->deleteRecord($token, $zone->id, $record->id);
        self::assertNull($provider->findRecord($token, $zone->id, $record->id));
        $this->expectException(DnsNotFoundException::class);
        $provider->deleteRecord($token, $zone->id, new ProviderRecordId($record->id->value));
    }

    /**
     * A zone of another account is not found.
     */
    #[Test]
    public function foreignZoneIsNotFound(): void
    {
        $provider = $this->createProvider();

        self::assertNull($provider->findZone($this->validToken(), $this->foreignZoneId()));
        $this->expectException(DnsNotFoundException::class);
        $provider->listRecords($this->validToken(), $this->foreignZoneId());
    }

    /**
     * What the call threw (null when it returned).
     *
     * @param callable(): mixed $call
     */
    protected static function thrown(callable $call): ?Throwable
    {
        $thrown = null;

        try {
            $call();
        } catch (Throwable $e) {
            $thrown = $e;
        }

        return $thrown;
    }

    /**
     * A cursor the provider never issued is refused.
     */
    #[Test]
    public function badCursorIsRefused(): void
    {
        $this->expectException(DnsValidationException::class);
        $this->createProvider()->listZones($this->validToken(), '../zones?page=2');
    }
}

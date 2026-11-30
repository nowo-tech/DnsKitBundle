<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Integration\Database;

use Nowo\DnsKitBundle\Domain\Dto\ConnectionView;
use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Dto\ProviderAccount;
use Nowo\DnsKitBundle\Domain\Dto\TokenCheck;
use Nowo\DnsKitBundle\Domain\Enum\ConnectionStatus;
use Nowo\DnsKitBundle\Domain\Enum\DnsScope;
use Nowo\DnsKitBundle\Domain\Enum\ScopeState;
use Nowo\DnsKitBundle\Domain\Enum\TokenStatus;
use Nowo\DnsKitBundle\Domain\Event\DnsConnectionAdded;
use Nowo\DnsKitBundle\Domain\Event\DnsConnectionChecked;
use Nowo\DnsKitBundle\Domain\Event\DnsConnectionRelabelled;
use Nowo\DnsKitBundle\Domain\Event\DnsConnectionRemoved;
use Nowo\DnsKitBundle\Domain\Event\DnsConnectionTokenReplaced;
use Nowo\DnsKitBundle\Domain\Exception\DnsAccessDeniedException;
use Nowo\DnsKitBundle\Domain\Exception\DnsAuthenticationException;
use Nowo\DnsKitBundle\Domain\Exception\DnsLimitExceededException;
use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;
use Nowo\DnsKitBundle\Domain\Exception\DnsSecretUnsealException;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use Nowo\DnsKitBundle\Domain\Exception\StaleDnsRecordException;
use Nowo\DnsKitBundle\Domain\Settings\DnsKitSettings;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\ConnectionLabel;
use Nowo\DnsKitBundle\Domain\Value\ProviderKey;
use Nowo\DnsKitBundle\Domain\Value\SealedSecret;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\DnsKitBundle\Infrastructure\Dbal\TableNames;
use Nowo\DnsKitBundle\Testing\FakeCloudflareApi;
use Nowo\DnsKitBundle\Tests\Support\Harness;
use Nowo\DnsKitBundle\Tests\Support\TestDatabase;
use Nowo\DnsKitBundle\Tests\Support\TestStrings;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_map;
use function bin2hex;
use function random_bytes;

/**
 * Connections end to end (contract sections 8, 10, 12): check, add, replace, relabel, remove, recheck, list.
 */
final class ConnectionServiceTest extends TestCase
{
    private Harness $h;

    protected function setUp(): void
    {
        $this->h = Harness::fresh();
    }

    protected function tearDown(): void
    {
        $this->h->connection->close();
    }

    #[Test]
    public function addChecksSealsAndPublishes(): void
    {
        $token = $this->h->token();
        $check = $this->h->connections->check(Harness::ctx(), $token);
        self::assertSame(TokenStatus::Active, $check->status);
        // No zone yet: the zone-level scopes cannot be proven.
        self::assertSame(ScopeState::Unknown, $check->scope(DnsScope::DnsRead));
        $this->h->api->addZone(Harness::ACC1, 'example.com', 'active', ['#zone:read', '#dns_records:edit']);
        $check = $this->h->connections->check(Harness::ctx(), $token);
        self::assertSame(ScopeState::Present, $check->scope(DnsScope::DnsRead));
        self::assertSame(ScopeState::Present, $check->scope(DnsScope::DnsEdit));
        self::assertSame(ScopeState::Missing, $check->scope(DnsScope::ZoneEdit));

        $view = $this->h->connections->add(Harness::ctx(), new ConnectionLabel(' Main  '), $token, new ProviderKey('cloudflare'));
        self::assertSame('Main', $view->label);
        self::assertSame($token->last4(), $view->tokenLast4);
        self::assertSame(1, $view->version);
        self::assertSame([Harness::ACC1], array_map(static fn (ProviderAccount $a): string => $a->id->value, $view->accounts));
        self::assertInstanceOf(DnsConnectionAdded::class, $this->h->events->events[0]);
        self::assertSame('dns.connection.added', $this->h->audit->entries[0]->key);

        $row = $this->h->connection->fetchAssociative('SELECT token_sealed, token_key_id, token_last4, slot FROM ' . (new TableNames())->connection());
        self::assertIsArray($row);
        self::assertStringStartsWith('v1.k1.', TestStrings::of($row['token_sealed']));
        self::assertStringNotContainsString($token->reveal(), TestStrings::of($row['token_sealed']));
        self::assertSame(1, TestDatabase::int($row['slot']));

        self::assertCount(1, $this->h->connections->list(Harness::ctx()));
        self::assertSame([], $this->h->connections->list(Harness::ctx('globex')));
    }

    #[Test]
    public function addRefusesInactiveTokensDuplicatesAndTheCap(): void
    {
        try {
            $this->h->connections->add(Harness::ctx(), new ConnectionLabel('Expired'), $this->h->token(null, [Harness::ACC1], FakeCloudflareApi::ALL_SCOPES, 'expired'));
            self::fail('expired');
        } catch (DnsAuthenticationException) {
        }
        $this->h->connect('acme', 'Main');
        try {
            $this->h->connect('acme', 'MAIN');
            self::fail('duplicate');
        } catch (DnsValidationException $e) {
            self::assertSame('label_duplicate', $e->reason);
        }
        $this->h->settings->settings = new DnsKitSettings(maxConnectionsPerTenant: 2);
        $this->h->connect('acme', 'Second');
        try {
            $this->h->connect('acme', 'Third');
            self::fail('cap');
        } catch (DnsLimitExceededException) {
        }
        // The cap is per tenant.
        $this->h->connect('globex', 'Main');
        self::assertCount(1, $this->h->connections->list(Harness::ctx('globex')));
    }

    #[Test]
    public function replaceRelabelRemoveUnderVersion(): void
    {
        $id    = new ConnectionId($this->h->connect());
        $old   = $this->h->connections->list(Harness::ctx())[0];
        $token = $this->h->token();
        $view  = $this->h->connections->replaceToken(Harness::ctx(), $id, $token, 1);
        self::assertSame(2, $view->version);
        self::assertSame($token->last4(), $view->tokenLast4);
        $replaced = $this->h->events->events[1];
        self::assertInstanceOf(DnsConnectionTokenReplaced::class, $replaced);
        self::assertSame([$old->tokenLast4, $token->last4()], [$replaced->previousLast4, $replaced->newLast4]);

        try {
            $this->h->connections->relabel(Harness::ctx(), $id, new ConnectionLabel('Other'), 1);
            self::fail('stale');
        } catch (StaleDnsRecordException) {
        }
        self::assertSame('Other', $this->h->connections->relabel(Harness::ctx(), $id, new ConnectionLabel('Other'), 2)->label);
        self::assertInstanceOf(DnsConnectionRelabelled::class, $this->h->events->events[2]);

        $this->h->connect('acme', 'Taken');
        try {
            $this->h->connections->relabel(Harness::ctx(), $id, new ConnectionLabel('taken'), 3);
            self::fail('duplicate');
        } catch (DnsValidationException $e) {
            self::assertSame('label_duplicate', $e->reason);
        }

        try {
            $this->h->connections->remove(Harness::ctx(), $id, 2);
            self::fail('stale');
        } catch (StaleDnsRecordException) {
        }
        $this->h->connections->remove(Harness::ctx(), $id, 3);
        self::assertInstanceOf(DnsConnectionRemoved::class, $this->h->events->events[4]);
        $this->expectException(DnsNotFoundException::class);
        $this->h->connections->remove(Harness::ctx(), $id, 3);
    }

    #[Test]
    public function aConcurrentChangeBetweenReadAndWriteIsStale(): void
    {
        $id = new ConnectionId($this->h->connect());
        // Another writer bumps the version after our read.
        $this->h->connection->executeStatement('UPDATE ' . (new TableNames())->connection() . ' SET version = 7');
        foreach ([
            fn (): ConnectionView => $this->h->connections->relabel(Harness::ctx(), $id, new ConnectionLabel('X'), 7),
        ] as $call) {
            self::assertSame(8, $call()->version);
        }
        $this->h->connection->executeStatement('UPDATE ' . (new TableNames())->connection() . ' SET version = 9');
        try {
            $this->h->connections->remove(Harness::ctx(), $id, 8);
            self::fail('stale');
        } catch (StaleDnsRecordException) {
        }
    }

    #[Test]
    public function recheckKeepsTheNewerResultAndMarksInvalid(): void
    {
        $value = 'test_' . bin2hex(random_bytes(20));
        $id    = new ConnectionId($this->h->connect('acme', 'Main', $this->h->token($value)));
        $this->h->clock->sleep(60);
        $view = $this->h->connections->recheck(Harness::ctx(), $id);
        self::assertSame(ConnectionStatus::Active, $view->status);
        self::assertInstanceOf(DnsConnectionChecked::class, $this->h->events->events[1]);

        // The token was revoked at Cloudflare.
        $this->h->api->addToken($value, [Harness::ACC1], [], 'disabled');
        $this->h->clock->sleep(60);
        $view = $this->h->connections->recheck(Harness::ctx(), $id);
        self::assertSame(TokenStatus::Disabled, $view->tokenStatus);
        self::assertSame(ConnectionStatus::Invalid, $view->status);
        // An invalid connection cannot be used for provider calls.
        $this->expectException(DnsAuthenticationException::class);
        $this->h->zones->listLive(Harness::ctx(), $id);
    }

    #[Test]
    public function aTokenThatDoesNotOpenMarksTheConnectionInvalid(): void
    {
        $id = new ConnectionId($this->h->connect());
        $this->h->connection->executeStatement('UPDATE ' . (new TableNames())->connection() . ' SET token_sealed = ?', [(new SealedSecret('k1', 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'))->envelope()]);
        try {
            $this->h->connections->recheck(Harness::ctx(), $id);
            self::fail('does not open');
        } catch (DnsSecretUnsealException) {
        }
        self::assertSame(ConnectionStatus::Invalid, $this->h->connections->list(Harness::ctx())[0]->status);
    }

    #[Test]
    public function theGuardRunsFirst(): void
    {
        $id                       = new ConnectionId($this->h->connect());
        $this->h->checker->grants = ['acme|alice|view'];
        self::assertCount(1, $this->h->connections->list(Harness::ctx()));
        foreach ([
            fn (): TokenCheck => $this->h->connections->check(Harness::ctx(), $this->h->token()),
            fn (): ConnectionView => $this->h->connections->add(Harness::ctx(), new ConnectionLabel('X'), $this->h->token()),
            fn (): ConnectionView => $this->h->connections->replaceToken(Harness::ctx(), $id, $this->h->token(), 1),
            fn (): ConnectionView => $this->h->connections->relabel(Harness::ctx(), $id, new ConnectionLabel('X'), 1),
            fn () => $this->h->connections->remove(Harness::ctx(), $id, 1),
            fn (): ConnectionView => $this->h->connections->recheck(Harness::ctx(), $id),
        ] as $call) {
            try {
                $call();
                self::fail('denied');
            } catch (DnsAccessDeniedException $e) {
                self::assertSame(DnsAccessDeniedException::PERMISSION, $e->reason);
            }
        }
        $this->h->checker->disabled = ['acme'];
        try {
            $this->h->connections->list(Harness::ctx());
            self::fail('plan');
        } catch (DnsAccessDeniedException $e) {
            self::assertSame(DnsAccessDeniedException::PLAN, $e->reason);
        }
        // A system run skips the person check, never the gate.
        $this->h->checker->disabled = [];
        $this->h->checker->grants   = [];
        self::assertCount(1, $this->h->connections->list(DnsCommandContext::system(new TenantRef('acme'))));
    }
}

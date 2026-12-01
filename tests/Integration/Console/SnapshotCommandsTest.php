<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Integration\Console;

use Nowo\DnsKitBundle\Application\DnsConnectionServiceInterface;
use Nowo\DnsKitBundle\Application\DnsSnapshotRefresherInterface;
use Nowo\DnsKitBundle\Bridge\Messenger\MessengerDnsRefreshQueue;
use Nowo\DnsKitBundle\Bridge\Scheduler\RefreshAllDnsConnections;
use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Port\DnsRefreshQueueInterface;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\DnsKitBundle\Infrastructure\Support\DeferredDnsRefreshQueue;
use Nowo\DnsKitBundle\Infrastructure\Support\SingleTenantResolver;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Command\CommandSupport;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Command\ConnectionPurgeCommand;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Command\RefreshCommand;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Command\SnapshotPurgeCommand;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Command\TenantEraseCommand;
use Nowo\DnsKitBundle\Testing\FakeCloudflareApi;
use Nowo\DnsKitBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\DnsKitBundle\Tests\Support\Harness;
use Nowo\DnsKitBundle\Tests\Support\Tokens;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;

use function preg_match;

/**
 * The 0.2.0 commands through the kernel (refresh, snapshot:purge, connection:purge, tenant:erase, schema-check with the
 * snapshot tables) and the Messenger / Scheduler wiring; then their lock-conflict exits on a hand-wired kit.
 */
final class SnapshotCommandsTest extends KernelTestCase
{
    #[Test]
    public function theSnapshotRunsFromTheConsoleAndMessenger(): void
    {
        $this->boot(['snapshot' => ['enabled' => true], 'refresh' => ['scheduler' => ['enabled' => true]]]);
        $api   = $this->service('test.fake_api', FakeCloudflareApi::class);
        $token = Tokens::random();
        $api->addToken($token, [Harness::ACC1]);
        $api->addZone(Harness::ACC1, 'example.com');
        $add = $this->tester('nowo:dns-kit:connection:add', [$token]);
        self::assertSame(Command::SUCCESS, $add->execute(['label' => 'Main', '--tenant' => 'acme'], ['interactive' => false]));
        self::assertSame(1, preg_match('/Connection ([0-9a-f-]{36}) added/', $add->getDisplay(), $m));
        $id = $m[1];

        $refresh = $this->tester('nowo:dns-kit:refresh');
        self::assertSame(Command::SUCCESS, $refresh->execute(['id' => $id, '--tenant' => 'acme']), $refresh->getDisplay());
        self::assertStringContainsString('refreshed', $refresh->getDisplay());
        self::assertSame(Command::SUCCESS, $refresh->execute(['--tenant' => 'acme']), $refresh->getDisplay());
        self::assertSame(Command::SUCCESS, $refresh->execute(['--all' => true]), $refresh->getDisplay());
        self::assertSame(Command::SUCCESS, $refresh->execute(['--all' => true, '--requested' => true]));
        self::assertSame(Command::FAILURE, $refresh->execute(['id' => 'nope', '--tenant' => 'acme']));
        // The console retries a 5xx twice (cli SAPI), then the run fails.
        $api->queue(FakeCloudflareApi::error(500, 1000), FakeCloudflareApi::error(500, 1000), FakeCloudflareApi::error(500, 1000));
        self::assertSame(Command::FAILURE, $refresh->execute(['id' => $id, '--tenant' => 'acme']));
        self::assertStringContainsString('DNS_008', $refresh->getDisplay());

        $schema = $this->tester('nowo:dns-kit:schema-check');
        self::assertSame(Command::SUCCESS, $schema->execute([]), $schema->getDisplay());

        // Messenger (no routing in the test: the handlers run at once).
        self::assertInstanceOf(MessengerDnsRefreshQueue::class, $this->container()->get(DnsRefreshQueueInterface::class));
        $bus = $this->service('messenger.default_bus', MessageBusInterface::class);
        $bus->dispatch(new RefreshAllDnsConnections());
        self::assertSame(1, $this->service(DnsSnapshotRefresherInterface::class, DnsSnapshotRefresherInterface::class)->refreshTenant(DnsCommandContext::system(new TenantRef('acme')))[0]->zoneCount);

        self::assertSame(Command::SUCCESS, $this->tester('nowo:dns-kit:snapshot:purge')->execute([]));
        $remove = $this->tester('nowo:dns-kit:connection:remove');
        self::assertSame(Command::SUCCESS, $remove->execute(['id' => $id, '--tenant' => 'acme', '--expected-version' => (string) $this->version($id)]), $remove->getDisplay());
        self::assertSame(Command::SUCCESS, $this->tester('nowo:dns-kit:connection:purge')->execute([]));
        $erase = $this->tester('nowo:dns-kit:tenant:erase');
        self::assertNotSame(Command::SUCCESS, $erase->execute(['tenant' => 'acme']), 'without --force');
        self::assertStringContainsString('DNS_001', $erase->getDisplay());
        self::assertSame(Command::SUCCESS, $erase->execute(['tenant' => 'acme', '--force' => true]));
        self::assertSame(Command::SUCCESS, $this->tester('nowo:dns-kit:connection:list')->execute(['--tenant' => 'acme']));
    }

    #[Test]
    public function withoutMessengerRequestsWaitForTheNextRun(): void
    {
        $this->boot(['snapshot' => ['enabled' => true]], ['no_messenger' => true]);
        self::assertInstanceOf(DeferredDnsRefreshQueue::class, $this->container()->get(DnsRefreshQueueInterface::class));
    }

    #[Test]
    public function lockConflictsExitWithFailure(): void
    {
        $h = Harness::withSnapshot();
        $h->connect();
        $support = new CommandSupport(new SingleTenantResolver());
        $h->runner->failNext(1);
        self::assertSame(Command::FAILURE, (new CommandTester(new SnapshotPurgeCommand($h->maintenance)))->execute([]));
        $h->runner->failNext(1);
        self::assertSame(Command::FAILURE, (new CommandTester(new TenantEraseCommand($h->maintenance)))->execute(['tenant' => 'acme', '--force' => true]));
        $h->runner->failNext(1);
        self::assertSame(Command::SUCCESS, (new CommandTester(new RefreshCommand($h->refresher, $support)))->execute(['--tenant' => 'acme']), 'a run whose lease meets a conflict is skipped');
        $h->connection->executeStatement("UPDATE nowo_dns_connection SET status = 'removing'");
        $h->runner->failNext(1);
        self::assertSame(Command::FAILURE, (new CommandTester(new ConnectionPurgeCommand($h->maintenance)))->execute([]));
        $h->connection->close();
    }

    /**
     * The version of a connection of tenant acme.
     */
    private function version(string $id): int
    {
        foreach ($this->service(DnsConnectionServiceInterface::class, DnsConnectionServiceInterface::class)->list(DnsCommandContext::system(new TenantRef('acme'))) as $view) {
            if ($view->id->value === $id) {
                return $view->version;
            }
        }

        return 0;
    }

    /**
     * @param list<string> $inputs
     */
    private function tester(string $name, array $inputs = []): CommandTester
    {
        self::assertNotNull($this->kernel);
        $tester = new CommandTester((new Application($this->kernel))->find($name));
        if ($inputs !== []) {
            $tester->setInputs($inputs);
        }

        return $tester;
    }
}

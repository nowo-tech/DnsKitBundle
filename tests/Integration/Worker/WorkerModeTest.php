<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Integration\Worker;

use Nowo\DnsKitBundle\Application\DnsConnectionServiceInterface;
use Nowo\DnsKitBundle\Application\DnsZoneServiceInterface;
use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\ConnectionLabel;
use Nowo\DnsKitBundle\Domain\Value\DnsApiToken;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\DnsKitBundle\Testing\FakeCloudflareApi;
use Nowo\DnsKitBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\DnsKitBundle\Tests\Support\Harness;
use Nowo\DnsKitBundle\Tests\Support\Tokens;
use PHPUnit\Framework\Attributes\Test;

use function gc_collect_cycles;
use function memory_get_usage;

/**
 * FrankenPHP worker mode without a kernel reset (REQ-RUNTIME-002, contract section 18): 500 service calls alternating
 * between two tenants on one booted kernel. No tenant, actor, token or connection leaks between calls (each tenant
 * only ever sees its own connection; the other's id is "not found"), and memory stays flat.
 */
final class WorkerModeTest extends KernelTestCase
{
    #[Test]
    public function fiveHundredAlternatingCallsShareNothing(): void
    {
        $this->boot(['security' => ['access_checker' => 'test.checker']], ['no_debug' => true], 'standard');
        $api = $this->service('test.fake_api', FakeCloudflareApi::class);
        $api->addAccount(Harness::ACC2, 'Globex');
        $connections = $this->service(DnsConnectionServiceInterface::class, DnsConnectionServiceInterface::class);
        $zones       = $this->service(DnsZoneServiceInterface::class, DnsZoneServiceInterface::class);
        $ids         = [];
        foreach (['acme' => Harness::ACC1, 'globex' => Harness::ACC2] as $tenant => $account) {
            $token = Tokens::random();
            $api->addToken($token, [$account]);
            $api->addZone($account, $tenant . '.example');
            $ids[$tenant] = $connections->add($this->ctx($tenant), new ConnectionLabel('Main'), new DnsApiToken($token))->id;
        }

        $baseline = 0;
        for ($i = 0; $i < 500; ++$i) {
            $tenant = $i % 2 === 0 ? 'acme' : 'globex';
            $other  = $tenant === 'acme' ? 'globex' : 'acme';
            $page   = $zones->listLive($this->ctx($tenant), $ids[$tenant]);
            self::assertSame($tenant . '.example', $page->items[0]->name->value);
            self::assertSame([$ids[$tenant]->value], [$connections->list($this->ctx($tenant))[0]->id->value]);
            try {
                $zones->listLive($this->ctx($tenant), $ids[$other]);
                self::fail('foreign');
            } catch (DnsNotFoundException) {
            }
            if ($i === 50) {
                $api->requests = [];
                gc_collect_cycles();
                $baseline = memory_get_usage();
            }
            if ($i > 50 && $i % 50 === 0) {
                $api->requests = [];
            }
        }
        gc_collect_cycles();
        self::assertLessThan(2 * 1024 * 1024, memory_get_usage() - $baseline, 'flat memory across 450 calls');
    }

    private function ctx(string $tenant): DnsCommandContext
    {
        return DnsCommandContext::forActor(new TenantRef($tenant), new ActorRef('u-' . $tenant));
    }
}

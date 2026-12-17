<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Integration\Ui;

use Nowo\DnsKitBundle\Application\DnsConnectionServiceInterface;
use Nowo\DnsKitBundle\Application\DnsRecordServiceInterface;
use Nowo\DnsKitBundle\Application\DnsSnapshotReader;
use Nowo\DnsKitBundle\Application\DnsSnapshotReaderInterface;
use Nowo\DnsKitBundle\Application\DnsSnapshotRefresherInterface;
use Nowo\DnsKitBundle\Application\DnsZoneServiceInterface;
use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Dto\ZoneDeletion;
use Nowo\DnsKitBundle\Domain\Dto\ZoneFilter;
use Nowo\DnsKitBundle\Domain\Enum\DnsPermission;
use Nowo\DnsKitBundle\Domain\Exception\DnsNotFoundException;
use Nowo\DnsKitBundle\Domain\Port\DnsTenantGateInterface;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\ConnectionLabel;
use Nowo\DnsKitBundle\Domain\Value\DnsApiToken;
use Nowo\DnsKitBundle\Domain\Value\ProviderRecordId;
use Nowo\DnsKitBundle\Domain\Value\ProviderZoneId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\DnsKitBundle\Domain\Value\ZoneName;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Event\DnsAccessCheckEvent;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Event\DnsKitEvents;
use Nowo\DnsKitBundle\Testing\FakeCloudflareApi;
use Nowo\DnsKitBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\DnsKitBundle\Tests\Support\GrantChecker;
use Nowo\DnsKitBundle\Tests\Support\Harness;
use Nowo\DnsKitBundle\Tests\Support\Tokens;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Twig\Environment;

use function array_key_last;
use function dirname;
use function rawurlencode;
use function realpath;
use function sprintf;
use function str_contains;
use function str_repeat;
use function substr;

/**
 * The optional pages end to end on the kernel (contract section 16, REQ-UI-002): guest, viewer, manager; CSRF on every
 * POST; 404 on foreign, unknown or hidden ids; 403 for a refused permission or a gated tenant; Refresh answers 202; the token
 * never appears in a page.
 */
final class UiPagesTest extends KernelTestCase
{
    private const CONFIG = [
        'snapshot' => ['enabled' => true],
        'refresh'  => ['queue' => 'none'],
        'ui'       => ['enabled' => true, 'path_prefix' => '/dns'],
        'security' => ['access_roles' => ['ROLE_ADMIN', 'ROLE_VIEWER'], 'dashboard_roles' => ['ROLE_ADMIN', 'ROLE_VIEWER'], 'manage_roles' => ['ROLE_DNS'], 'settings_roles' => ['ROLE_DNS']],
    ];

    private KernelBrowser $client;

    private FakeCloudflareApi $api;

    protected function setUp(): void
    {
        $this->boot(self::CONFIG, ['ui' => true]);
        $client = $this->container()->get('test.client');
        self::assertInstanceOf(KernelBrowser::class, $client);
        $client->disableReboot();
        $this->client = $client;
        $this->api    = $this->service('test.fake_api', FakeCloudflareApi::class);
    }

    #[Test]
    public function theCanonicalNamespaceAndTheDeprecatedOneBothResolve(): void
    {
        $twig   = $this->service('twig', Environment::class);
        $loader = $twig->getLoader();
        foreach (['@NowoDnsKitBundle/zones.html.twig', '@!NowoDnsKitBundle/zones.html.twig', '@NowoDnsKit/zones.html.twig'] as $name) {
            self::assertTrue($loader->exists($name), $name);
        }
        self::assertSame(
            (string) realpath(dirname(__DIR__, 3) . '/src/Resources/views/zones.html.twig'),
            realpath($loader->getSourceContext('@NowoDnsKitBundle/zones.html.twig')->getPath()),
        );
    }

    #[Test]
    public function guestsAreSentToTheFirewallAndViewersSeeButDoNotManage(): void
    {
        $this->client->request('GET', '/dns');
        self::assertSame(401, $this->client->getResponse()->getStatusCode());

        $this->client->loginUser(new InMemoryUser('viewer', 'x', ['ROLE_VIEWER']), 'main');
        $page = $this->client->request('GET', '/dns');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $page->filter('[data-testid="dns-connections"]'));
        self::assertCount(0, $page->filter('a[href="/dns/connections/new"]'), 'no add action without ManageConnections');
        $this->client->request('GET', '/dns/connections/new');
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('dns-message', (string) $this->client->getResponse()->getContent());
        $this->client->request('GET', '/dns/zones/0190a000-0000-7000-8000-000000000001');
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    #[Test]
    public function aManagerAddsTestsRelabelsReplacesChecksRefreshesAndRemoves(): void
    {
        $token = Tokens::random();
        $this->api->addToken($token, [Harness::ACC1]);
        $zone = $this->api->addZone(Harness::ACC1, 'example.com');
        $this->api->addRecord($zone, ['type' => 'A', 'name' => 'www.example.com', 'content' => '192.0.2.10']);
        $this->client->loginUser(new InMemoryUser('admin', 'x', ['ROLE_SUPER']), 'main');

        $form = $this->client->request('GET', '/dns/connections/new')->filter('[data-testid="dns-connection-test"]')->form();
        $this->client->submit($form, ['connection[label]' => 'Main', 'connection[token]' => $token]);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $tested = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('dns-test-result', $tested);
        self::assertStringNotContainsString($token, $tested, 'the token is never echoed');

        $form = $this->client->getCrawler()->filter('[data-testid="dns-connection-form"] form')->form();
        $this->client->submit($form, ['connection[label]' => 'Main', 'connection[token]' => $token]);
        self::assertSame(303, $this->client->getResponse()->getStatusCode());
        $list = $this->client->followRedirect();
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), substr((string) $this->client->getResponse()->getContent(), 0, 3000));
        self::assertStringContainsString('Main', $list->filter('[data-testid="dns-connections"]')->text());
        self::assertStringNotContainsString($token, (string) $this->client->getResponse()->getContent());
        $id = $this->connectionId();

        // Relabel (version checked) and replace the token.
        $edit = $this->client->request('GET', '/dns/connections/' . $id . '/edit')->filter('[data-testid="dns-connection-form"] form')->form();
        $this->client->submit($edit, ['connection[label]' => 'Renamed']);
        self::assertSame(303, $this->client->getResponse()->getStatusCode());
        $stale = $this->client->request('GET', '/dns/connections/' . $id . '/edit')->filter('[data-testid="dns-connection-form"] form')->form();
        $this->client->submit($stale, ['connection[label]' => 'Stale', 'connection[version]' => '99']);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());

        $other = Tokens::random();
        $this->api->addToken($other, [Harness::ACC1]);
        $replace = $this->client->request('GET', '/dns/connections/' . $id . '/token')->filter('[data-testid="dns-connection-test"]')->form();
        $this->client->submit($replace, ['connection[token]' => $other]);
        self::assertStringContainsString('dns-test-result', (string) $this->client->getResponse()->getContent());
        $replace = $this->client->getCrawler()->filter('[data-testid="dns-connection-form"] form')->form();
        $this->client->submit($replace, ['connection[token]' => $other]);
        self::assertSame(303, $this->client->getResponse()->getStatusCode());
        $bad = $this->client->request('GET', '/dns/connections/' . $id . '/token')->filter('[data-testid="dns-connection-form"] form')->form();
        $this->client->submit($bad, ['connection[token]' => 'short']);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());

        // Check, refresh (202), zones from the snapshot.
        $this->client->request('GET', '/dns');
        $this->post('check');
        self::assertSame(303, $this->client->getResponse()->getStatusCode(), $this->client->getCrawler()->filter('[data-testid="dns-notice"]')->count() > 0 ? $this->client->getCrawler()->filter('[data-testid="dns-notice"]')->text() : 'no notice');
        $this->client->request('GET', '/dns');
        $this->post('refresh');
        self::assertSame(202, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('dns-notice', (string) $this->client->getResponse()->getContent());
        $this->service(DnsSnapshotRefresherInterface::class, DnsSnapshotRefresherInterface::class)->refreshNow(DnsCommandContext::system(new TenantRef('default')), new ConnectionId($id));
        self::assertCount(0, $this->client->request('GET', '/dns/zones?expiring=1')->filter('[data-testid="dns-zone-row"]'), 'expires in 32 days');
        $zones = $this->client->request('GET', '/dns/zones?q=example&connection=' . $id);
        self::assertCount(1, $zones->filter('[data-testid="dns-zone-row"]'));
        $zoneHref = (string) $zones->filter('[data-testid="dns-zone-row"] a')->attr('href');
        $detail   = $this->client->request('GET', $zoneHref . '?type=A&q=www');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $detail->filter('[data-testid="dns-record-row"]'));
        self::assertCount(1, $detail->filter('[data-testid="dns-zone-facts"]'));
        $this->client->request('GET', '/dns/zones?deleted=1&status=pending&page=2&per_page=25');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        // A POST without its CSRF token is refused; Remove needs the version.
        $this->client->request('POST', '/dns/connections/' . $id . '/remove', ['_token' => 'forged', 'version' => '1']);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        $this->client->request('GET', '/dns');
        $this->post('remove');
        self::assertSame(303, $this->client->getResponse()->getStatusCode());
        $this->client->followRedirect();
        self::assertStringContainsString('dns-notice', (string) $this->client->getResponse()->getContent());
        $this->client->request('GET', '/dns/connections/' . $id . '/edit');
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    #[Test]
    public function failuresOnTheListAndAGatedTenantAreShown(): void
    {
        $token = Tokens::random();
        $this->api->addToken($token, [Harness::ACC1]);
        $this->client->loginUser(new InMemoryUser('admin', 'x', ['ROLE_SUPER']), 'main');
        $connections = $this->service(DnsConnectionServiceInterface::class, DnsConnectionServiceInterface::class);
        $this->client->request('GET', '/dns');
        $form = $this->client->request('GET', '/dns/connections/new')->filter('[data-testid="dns-connection-form"] form')->form();
        $this->client->submit($form, ['connection[label]' => 'A', 'connection[token]' => str_repeat('unknown-', 5)]);
        self::assertSame(422, $this->client->getResponse()->getStatusCode(), 'an unknown token is refused');
        $this->client->submit($form, ['connection[label]' => 'A', 'connection[token]' => $token]);
        $id = $this->connectionId();

        $this->api->queue(FakeCloudflareApi::error(401, 10000));
        $this->client->request('GET', '/dns');
        $this->post('check');
        self::assertSame(303, $this->client->getResponse()->getStatusCode(), 'a refused check marks the connection invalid');
        $remove = $this->client->request('GET', '/dns')->filter('form[action$="/remove"]')->form();
        $this->client->submit($remove, ['version' => '99']);
        self::assertSame(409, $this->client->getResponse()->getStatusCode(), 'a stale removal is refused on the list');
        self::assertStringContainsString('dns-notice', (string) $this->client->getResponse()->getContent());

        $gate = new class implements DnsTenantGateInterface {
            public function isEnabled(TenantRef $tenant): bool
            {
                return false;
            }
        };
        unset($connections, $id, $gate);
        $this->boot(self::CONFIG + ['gate' => 'test.checker'], ['ui' => true]);
        $this->service('test.checker', GrantChecker::class)->disabled = ['default'];
        $client                                                       = $this->container()->get('test.client');
        self::assertInstanceOf(KernelBrowser::class, $client);
        $client->loginUser(new InMemoryUser('admin', 'x', ['ROLE_SUPER']), 'main');
        $client->request('GET', '/dns/zones');
        self::assertSame(403, $client->getResponse()->getStatusCode());
        self::assertTrue(str_contains((string) $client->getResponse()->getContent(), 'dns-message'));
        self::assertInstanceOf(EventDispatcherInterface::class, $this->container()->get('event_dispatcher'));
    }

    #[Test]
    public function listenerDeniesHideRowsAndBlockWrites(): void
    {
        $token = Tokens::random();
        $this->api->addToken($token, [Harness::ACC1]);
        $shop = $this->api->addZone(Harness::ACC1, 'shop.example');
        $this->api->addZone(Harness::ACC1, 'blog.example');
        $this->api->addRecord($shop, ['type' => 'A', 'name' => 'www.shop.example', 'content' => '192.0.2.1']);
        $secret      = $this->api->addRecord($shop, ['type' => 'TXT', 'name' => 'secret.shop.example', 'content' => 'hidden-value']);
        $connections = $this->service(DnsConnectionServiceInterface::class, DnsConnectionServiceInterface::class);
        $system      = DnsCommandContext::system(new TenantRef('default'));
        $id          = $connections->add($system, new ConnectionLabel('Main'), new DnsApiToken($token))->id;
        $hidden      = $connections->add($system, new ConnectionLabel('Hidden'), new DnsApiToken($token))->id;
        $refresher   = $this->service(DnsSnapshotRefresherInterface::class, DnsSnapshotRefresherInterface::class);
        $refresher->refreshNow($system, $id);
        $refresher->refreshNow($system, $hidden);

        $dispatcher = $this->service('event_dispatcher', EventDispatcherInterface::class);
        $dispatcher->addListener(DnsKitEvents::CONNECTION_ACCESS_CHECK, static function (DnsAccessCheckEvent $event) use ($hidden): void {
            if ($event->subject?->connection->equals($hidden) === true) {
                $event->deny();
            }
        });
        $blog = (string) array_key_last($this->api->zones());
        $dispatcher->addListener(DnsKitEvents::ZONE_ACCESS_CHECK, static function (DnsAccessCheckEvent $event) use ($blog): void {
            if ($event->permission === DnsPermission::View && $event->subject?->zone?->value === $blog) {
                $event->deny();
            }
        });
        $dispatcher->addListener(DnsKitEvents::RECORD_ACCESS_CHECK, static function (DnsAccessCheckEvent $event) use ($secret): void {
            if ($event->subject?->record?->value === $secret) {
                $event->deny();
            }
        });

        $this->client->loginUser(new InMemoryUser('admin', 'x', ['ROLE_SUPER']), 'main');
        $list = $this->client->request('GET', '/dns');
        self::assertStringContainsString('Main', $list->filter('[data-testid="dns-connections"]')->text());
        self::assertStringNotContainsString('Hidden', $list->filter('[data-testid="dns-connections"]')->text(), 'a denied connection is not listed');
        $this->client->request('GET', '/dns/connections/' . $hidden->value . '/edit');
        self::assertSame(404, $this->client->getResponse()->getStatusCode());

        $zones = $this->client->request('GET', '/dns/zones');
        self::assertCount(1, $zones->filter('[data-testid="dns-zone-row"]'), 'the hidden connection\'s zones and the denied zone are left out');
        self::assertStringContainsString('shop.example', $zones->filter('[data-testid="dns-zones"]')->text());
        $detail = $this->client->request('GET', (string) $zones->filter('[data-testid="dns-zone-row"] a')->attr('href'));
        self::assertCount(1, $detail->filter('[data-testid="dns-record-row"]'));
        self::assertStringNotContainsString('hidden-value', (string) $this->client->getResponse()->getContent(), 'a denied record is not shown');

        // A connection deny blocks every write below it (zone and record) as "not found", and the zone pages of that connection.
        $records = $this->service(DnsRecordServiceInterface::class, DnsRecordServiceInterface::class);
        $person  = DnsCommandContext::forActor(new TenantRef('default'), new ActorRef('admin'));
        foreach ([
            static fn () => $records->delete($person, $hidden, new ProviderZoneId($shop), new ProviderRecordId($secret)),
            fn () => $this->service(DnsZoneServiceInterface::class, DnsZoneServiceInterface::class)->delete($person, $hidden, new ProviderZoneId($shop), new ZoneDeletion(new ZoneName('shop.example'))),
        ] as $write) {
            try {
                $write();
                self::fail('denied');
            } catch (DnsNotFoundException) {
                // An object-level deny answers like an unknown id (ZGE-L2).
            }
        }
        self::assertArrayHasKey($secret, $this->api->records($shop), 'nothing was deleted at the provider');
        $hiddenZone = $this->service(DnsSnapshotReaderInterface::class, DnsSnapshotReaderInterface::class)->zones($system, new ZoneFilter($hidden))->items[0];
        $this->client->request('GET', '/dns/zones/' . $hiddenZone->id->value);
        self::assertSame(404, $this->client->getResponse()->getStatusCode(), 'a hidden connection\'s zone answers like the hidden connection (ZGB-I2)');

        // A refused value is a 400 page, not a 500.
        $this->client->request('GET', '/dns/zones?q=' . rawurlencode("bad\xff"));
        self::assertSame(400, $this->client->getResponse()->getStatusCode());
    }

    #[Test]
    public function aFilteredListCutAtTheScanCapSaysSo(): void
    {
        $token = Tokens::random();
        $this->api->addToken($token, [Harness::ACC1]);
        $zone = $this->api->addZone(Harness::ACC1, 'big.example');
        for ($i = 0; $i <= DnsSnapshotReader::SEARCH_SCAN; ++$i) {
            $this->api->addRecord($zone, ['type' => 'A', 'name' => sprintf('h%04d.big.example', $i), 'content' => '192.0.2.1']);
        }
        $system = DnsCommandContext::system(new TenantRef('default'));
        $id     = $this->service(DnsConnectionServiceInterface::class, DnsConnectionServiceInterface::class)->add($system, new ConnectionLabel('Main'), new DnsApiToken($token))->id;
        $this->service(DnsSnapshotRefresherInterface::class, DnsSnapshotRefresherInterface::class)->refreshNow($system, $id);

        $this->client->loginUser(new InMemoryUser('admin', 'x', ['ROLE_SUPER']), 'main');
        $href  = (string) $this->client->request('GET', '/dns/zones')->filter('[data-testid="dns-zone-row"] a')->attr('href');
        $first = $this->client->request('GET', $href . '?type=A&per_page=100');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $first->filter('[data-testid="dns-truncated"]'));
        $last = $this->client->request('GET', $href . '?type=A&per_page=100&page=' . (DnsSnapshotReader::SEARCH_SCAN / 100));
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(100, $last->filter('[data-testid="dns-record-row"]'), 'paging works up to the cap');
        self::assertCount(1, $last->filter('[data-testid="dns-truncated"]'));
        $this->client->request('GET', $href . '?type=A&per_page=100&page=' . (DnsSnapshotReader::SEARCH_SCAN / 100 + 1));
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'past the cap: an empty page, never an error');
        $this->client->request('GET', '/dns/zones?q=big');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    /**
     * Submits the first row action form of a kind on the current connections page.
     */
    private function post(string $kind): Crawler
    {
        $button = $this->client->getCrawler()->filter('form[action$="/' . $kind . '"]');
        self::assertGreaterThan(0, $button->count(), $kind);

        return $this->client->submit($button->first()->form());
    }

    /**
     * The id of the first connection of the default tenant.
     */
    private function connectionId(): string
    {
        $views = $this->service(DnsConnectionServiceInterface::class, DnsConnectionServiceInterface::class)->list(DnsCommandContext::system(new TenantRef('default')));
        self::assertNotEmpty($views);

        return $views[0]->id->value;
    }
}

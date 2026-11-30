<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Integration\Kernel;

use Nowo\AuditKitBundle\ActionLog\ActionLogRecorderInterface;
use Nowo\DnsKitBundle\Application\DnsConnectionServiceInterface;
use Nowo\DnsKitBundle\Application\DnsRecordServiceInterface;
use Nowo\DnsKitBundle\Application\DnsZoneServiceInterface;
use Nowo\DnsKitBundle\Application\ProviderRegistry;
use Nowo\DnsKitBundle\Bridge\AuditKit\AuditKitDnsAuditSink;
use Nowo\DnsKitBundle\Bridge\InstanceSettings\InstanceSettingsDnsKitSettingsProvider;
use Nowo\DnsKitBundle\Domain\Dto\DnsCommandContext;
use Nowo\DnsKitBundle\Domain\Enum\DnsPermission;
use Nowo\DnsKitBundle\Domain\Exception\DnsAccessDeniedException;
use Nowo\DnsKitBundle\Domain\Port\DnsAccessCheckerInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsActorResolverInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsAuditSinkInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsKitSettingsProviderInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsSecretBoxInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsTenantResolverInterface;
use Nowo\DnsKitBundle\Domain\Value\ActorRef;
use Nowo\DnsKitBundle\Domain\Value\ConnectionLabel;
use Nowo\DnsKitBundle\Domain\Value\DnsApiToken;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\DnsKitBundle\Domain\Value\ZoneName;
use Nowo\DnsKitBundle\Infrastructure\Cloudflare\CloudflareClient;
use Nowo\DnsKitBundle\Infrastructure\Secret\SodiumDnsSecretBox;
use Nowo\DnsKitBundle\Infrastructure\Support\PsrLogDnsAuditSink;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Security\AllowAllDnsAccessChecker;
use Nowo\DnsKitBundle\Testing\FakeCloudflareApi;
use Nowo\DnsKitBundle\Tests\Support\GrantChecker;
use Nowo\DnsKitBundle\Tests\Support\RecordingLogger;
use Nowo\DnsKitBundle\Tests\Support\TestDatabase;
use Nowo\DnsKitBundle\Tests\Support\Tokens;
use Nowo\InstanceSettingsBundle\Settings\InstanceSettingsInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

use function array_column;

/**
 * Both host kinds boot and run a write end to end through the container (REQ-ARCH-001, contract section 17); the
 * defaults, the bridges and the configuration errors.
 */
final class BundleWiringTest extends KernelTestCase
{
    #[Test]
    public function aStandardHostRunsWithTheDefaults(): void
    {
        $this->boot([], ['security' => true]);
        $api   = $this->service('test.fake_api', FakeCloudflareApi::class);
        $token = Tokens::random();
        $api->addToken($token, ['a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1']);

        self::assertInstanceOf(SodiumDnsSecretBox::class, $this->container()->get(DnsSecretBoxInterface::class));
        self::assertInstanceOf(PsrLogDnsAuditSink::class, $this->container()->get(DnsAuditSinkInterface::class));
        self::assertSame('default', $this->service(DnsTenantResolverInterface::class, DnsTenantResolverInterface::class)->current()?->value);
        self::assertSame(['cloudflare'], $this->service(ProviderRegistry::class, ProviderRegistry::class)->keys());

        $connections = $this->service(DnsConnectionServiceInterface::class, DnsConnectionServiceInterface::class);
        $ctx         = DnsCommandContext::forActor(new TenantRef('default'), new ActorRef('admin'));
        // Deny by default: nobody holds the permission lists until the host maps them.
        try {
            $connections->list($ctx);
            self::fail('nobody by default');
        } catch (DnsAccessDeniedException) {
        }

        // The console builds system contexts; a person needs the configured roles.
        $view = $connections->add(DnsCommandContext::system(new TenantRef('default')), new ConnectionLabel('Main'), new DnsApiToken($token));
        $zone = $this->service(DnsZoneServiceInterface::class, DnsZoneServiceInterface::class)->create(DnsCommandContext::system(new TenantRef('default')), $view->id, new ZoneName('example.com'));
        self::assertSame('example.com', $zone->zone?->name->value);
        self::assertInstanceOf(DnsRecordServiceInterface::class, $this->container()->get(DnsRecordServiceInterface::class));
        $logger = $this->service('logger', RecordingLogger::class);
        self::assertContains('DNS kit audit: {key}', array_column($logger->records, 'message'));
        foreach ($api->requests as $request) {
            self::assertStringStartsWith(CloudflareClient::BASE_URL, $request['url']);
        }
    }

    #[Test]
    public function theRoleCheckerReadsTheSecurityUser(): void
    {
        $this->boot(['security' => ['access_roles' => ['ROLE_ADMIN'], 'dashboard_roles' => ['ROLE_DNS'], 'settings_roles' => ['ROLE_DNS']]], ['security' => true]);
        $checker = $this->service(DnsAccessCheckerInterface::class, DnsAccessCheckerInterface::class);
        $tokens  = $this->service('security.token_storage', TokenStorageInterface::class);
        $tenant  = new TenantRef('default');
        self::assertFalse($checker->isGranted(DnsPermission::View, $tenant, new ActorRef('admin')), 'no user yet');
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser('admin', null, ['ROLE_SUPER']), 'main', ['ROLE_SUPER']));
        self::assertSame('admin', $this->service(DnsActorResolverInterface::class, DnsActorResolverInterface::class)->current()?->value);
        self::assertTrue($checker->isGranted(DnsPermission::View, $tenant, new ActorRef('admin')), 'through the role hierarchy');
        self::assertTrue($checker->isGranted(DnsPermission::ManageConnections, $tenant, new ActorRef('admin')));
        self::assertFalse($checker->isGranted(DnsPermission::Delete, $tenant, new ActorRef('admin')), 'manage_roles is empty');
        self::assertFalse($checker->isGranted(DnsPermission::View, $tenant, new ActorRef('mallory')), 'the actor must be the user');
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser('viewer', null, ['ROLE_VIEWER']), 'main', ['ROLE_VIEWER']));
        self::assertFalse($checker->isGranted(DnsPermission::View, $tenant, new ActorRef('viewer')));
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser('bad id', null, ['ROLE_VIEWER']), 'main', ['ROLE_VIEWER']));
        self::assertNull($this->service(DnsActorResolverInterface::class, DnsActorResolverInterface::class)->current());
    }

    #[Test]
    public function aDddHostUsesItsOwnPortsAndConnection(): void
    {
        $this->boot([], [], 'ddd');
        $api   = $this->service('test.fake_api', FakeCloudflareApi::class);
        $token = Tokens::random();
        $api->addToken($token, ['a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1']);
        $checker = $this->service('test.checker', GrantChecker::class);
        self::assertSame($checker, $this->container()->get(DnsAccessCheckerInterface::class));
        self::assertSame($this->container()->get('test.settings'), $this->container()->get(DnsKitSettingsProviderInterface::class));

        $connections = $this->service(DnsConnectionServiceInterface::class, DnsConnectionServiceInterface::class);
        $ctx         = DnsCommandContext::forActor(new TenantRef('org-42'), new ActorRef('u-7'));
        $view        = $connections->add($ctx, new ConnectionLabel('Main'), new DnsApiToken($token));
        self::assertSame(1, TestDatabase::int($this->connection()->fetchOne('SELECT COUNT(*) FROM host_dns_connection')));
        $checker->disabled = ['org-42'];
        $this->expectException(DnsAccessDeniedException::class);
        $connections->recheck($ctx, $view->id);
    }

    #[Test]
    public function theBridgesSwitchOnWithTheirPackages(): void
    {
        $this->boot(['instance_settings' => ['enabled' => true], 'security' => ['access_checker' => 'allow_all', 'allow_unauthenticated' => true]], ['auditkit' => true, 'instance_settings' => true], 'standard', false);
        self::assertNotNull($this->kernel);
        $this->kernel->getContainer()->set(ActionLogRecorderInterface::class, $this->createStub(ActionLogRecorderInterface::class));
        $this->kernel->getContainer()->set(InstanceSettingsInterface::class, $this->createStub(InstanceSettingsInterface::class));
        self::assertInstanceOf(AuditKitDnsAuditSink::class, $this->container()->get(DnsAuditSinkInterface::class));
        self::assertInstanceOf(InstanceSettingsDnsKitSettingsProvider::class, $this->container()->get(DnsKitSettingsProviderInterface::class));
        self::assertInstanceOf(AllowAllDnsAccessChecker::class, $this->container()->get(DnsAccessCheckerInterface::class));
        self::assertTrue($this->container()->has(ActionLogRecorderInterface::class));
        self::assertTrue($this->container()->has(InstanceSettingsInterface::class));
    }

    #[Test]
    public function auditKitWithoutItsBundleKeepsTheLogSink(): void
    {
        $this->boot(['audit' => ['auditkit' => true]], [], 'standard', false);
        self::assertInstanceOf(PsrLogDnsAuditSink::class, $this->container()->get(DnsAuditSinkInterface::class));
        self::assertFalse($this->container()->has(AuditKitDnsAuditSink::class));
    }

    #[Test]
    public function aMissingSecretBoxFailsTheBuild(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('nowo_dns_kit.secrets needs keys');
        $this->boot(['secrets' => ['keys' => [], 'current_key_id' => null]], [], 'standard', false);
    }

    #[Test]
    public function allowAllNeedsAllowUnauthenticated(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->boot(['security' => ['access_checker' => 'allow_all']], [], 'standard', false);
    }
}

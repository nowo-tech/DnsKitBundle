<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Unit\Bridge;

use DateTimeImmutable;
use Nowo\AuditKitBundle\ActionLog\ActionLogRecorderInterface;
use Nowo\DnsKitBundle\Bridge\AuditKit\AuditKitDnsAuditSink;
use Nowo\DnsKitBundle\Bridge\InstanceSettings\DnsKitSettingsSection;
use Nowo\DnsKitBundle\Bridge\InstanceSettings\InstanceSettingsDnsKitSettingsProvider;
use Nowo\DnsKitBundle\Domain\Dto\DnsAuditEntry;
use Nowo\DnsKitBundle\Domain\Settings\DnsKitSettings;
use Nowo\DnsKitBundle\Domain\Value\ConnectionId;
use Nowo\DnsKitBundle\Domain\Value\TenantRef;
use Nowo\DnsKitBundle\Tests\Support\FixedSettings;
use Nowo\InstanceSettingsBundle\Section\SettingFallback;
use Nowo\InstanceSettingsBundle\Section\SettingField;
use Nowo\InstanceSettingsBundle\Settings\InstanceSettingsInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function count;
use function iterator_to_array;

/**
 * The AuditKit and Instance Settings bridges.
 */
final class BridgesTest extends TestCase
{
    #[Test]
    public function auditKitRecordsTheEntryScopedToTheTenant(): void
    {
        $recorder = $this->createMock(ActionLogRecorderInterface::class);
        $entry    = new DnsAuditEntry('dns.zone.created', new TenantRef('acme'), null, new ConnectionId('01936f2a-0000-7000-8000-000000000001'), new DateTimeImmutable('2026-12-01'), ['zone_id' => 'z']);
        $recorder->expects(self::once())->method('recordAndFlush')->with('dns.zone.created', null, null, $entry->toArray(), 'acme');
        (new AuditKitDnsAuditSink($recorder))->record($entry);
    }

    #[Test]
    public function instanceSettingsOverrideOnlyRuntimeSettings(): void
    {
        $store = $this->createMock(InstanceSettingsInterface::class);
        $store->method('isOverridden')->willReturnCallback(static fn (string $key): bool => $key === 'dns_kit.outbound_timeout' || $key === 'dns_kit.audit_fail_mode');
        $store->method('get')->willReturnCallback(static fn (string $key): string|int => $key === 'dns_kit.outbound_timeout' ? 999 : 'strict');
        $fallback = new FixedSettings(new DnsKitSettings(outboundEnabled: false, retries: 4));
        $settings = (new InstanceSettingsDnsKitSettingsProvider($store, $fallback))->settings();
        self::assertSame([60, 4, 'strict', false], [$settings->timeout, $settings->retries, $settings->auditFailMode, $settings->outboundEnabled]);

        $broken = $this->createMock(InstanceSettingsInterface::class);
        $broken->method('isOverridden')->willThrowException(new RuntimeException('store down'));
        self::assertSame($fallback->settings, (new InstanceSettingsDnsKitSettingsProvider($broken, $fallback))->settings());
        self::assertSame('outbound_max_duration', InstanceSettingsDnsKitSettingsProvider::field('outbound.max_duration'));
    }

    #[Test]
    public function theSectionDeclaresTheRuntimeSettingsWithFallbacks(): void
    {
        $section = new DnsKitSettingsSection(new FixedSettings());
        self::assertSame(['dns_kit', 'settings.label', 'NowoDnsKitBundle', 'settings.intro', 'tabler:world-www'], [$section->getName(), $section->getLabel(), $section->getTranslationDomain(), $section->getIntro(), $section->getIcon()]);
        $fields = iterator_to_array($section->getFields(), false);
        self::assertCount(count(DnsKitSettings::runtimeDefinitions()), $fields);
        self::assertContainsOnlyInstancesOf(SettingField::class, $fields);
        $fallbacks = iterator_to_array($section->getFallbacks(), false);
        self::assertCount(count(DnsKitSettings::runtimeDefinitions()), $fallbacks);
        self::assertContainsOnlyInstancesOf(SettingFallback::class, $fallbacks);
    }
}

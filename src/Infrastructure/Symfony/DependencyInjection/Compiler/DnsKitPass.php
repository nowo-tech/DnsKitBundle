<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler;

use Nowo\DnsKitBundle\Bridge\AuditKit\AuditKitDnsAuditSink;
use Nowo\DnsKitBundle\Domain\Port\DnsAuditSinkInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Switches the audit sink to AuditKit when its bridge was defined and AuditKit's recorder service exists (package
 * installed and bundle registered); otherwise drops the bridge definition, so the PSR-3 sink stays.
 */
final class DnsKitPass implements CompilerPassInterface
{
    /**
     * {@inheritDoc}
     */
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(AuditKitDnsAuditSink::class)) {
            return;
        }
        if ($container->has('Nowo\AuditKitBundle\ActionLog\ActionLogRecorderInterface')) {
            $container->setAlias(DnsAuditSinkInterface::class, AuditKitDnsAuditSink::class)->setPublic(true);

            return;
        }
        $container->removeDefinition(AuditKitDnsAuditSink::class);
    }
}

<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler;

use Nowo\DnsKitBundle\Bridge\AuditKit\AuditKitDnsAuditSink;
use Nowo\DnsKitBundle\Bridge\Messenger\MessengerDnsConnectionPurgeQueue;
use Nowo\DnsKitBundle\Bridge\Messenger\MessengerDnsRefreshQueue;
use Nowo\DnsKitBundle\Domain\Port\DnsAccessCheckerInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsAuditSinkInterface;
use Nowo\DnsKitBundle\Domain\Port\DnsRefreshQueueInterface;
use Nowo\DnsKitBundle\Infrastructure\Symfony\Controller\DnsKitController;
use Nowo\DnsKitBundle\Infrastructure\Symfony\DependencyInjection\Requirement;
use Nowo\DnsKitBundle\Infrastructure\Symfony\DependencyInjection\ServiceDefinitions;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Choices that need the whole container: the audit sink switches to AuditKit when its bridge was defined and
 * AuditKit's recorder service exists (otherwise the bridge definition is dropped and the PSR-3 sink stays);
 * `refresh.queue: auto` becomes Messenger when a message bus service exists (otherwise the deferred queue stays);
 * the connection purge queue follows the same choice; `refresh.queue: messenger` without a bus and the pages without
 * form CSRF protection fail the build; without an event dispatcher the guard asks the access
 * checker directly (no access-check events).
 */
final class DnsKitPass implements CompilerPassInterface
{
    /**
     * {@inheritDoc}
     */
    public function process(ContainerBuilder $container): void
    {
        if ($container->hasAlias(ServiceDefinitions::QUEUE_AUTO) && $container->hasDefinition(MessengerDnsRefreshQueue::class) && $container->has(MessageBusInterface::class)) {
            $container->setAlias(ServiceDefinitions::QUEUE_AUTO, MessengerDnsRefreshQueue::class);
        }
        if ($container->hasAlias(ServiceDefinitions::PURGE_AUTO) && $container->hasDefinition(MessengerDnsConnectionPurgeQueue::class) && $container->has(MessageBusInterface::class)) {
            $container->setAlias(ServiceDefinitions::PURGE_AUTO, MessengerDnsConnectionPurgeQueue::class);
        }
        if ($container->hasDefinition(MessengerDnsRefreshQueue::class) && !$container->has(MessageBusInterface::class)) {
            Requirement::check(!$container->hasAlias(DnsRefreshQueueInterface::class) || (string) $container->getAlias(DnsRefreshQueueInterface::class) !== MessengerDnsRefreshQueue::class, 'nowo_dns_kit.refresh.queue: messenger needs a message bus (framework.messenger).');
            $container->removeDefinition(MessengerDnsRefreshQueue::class);
            $container->removeDefinition(MessengerDnsConnectionPurgeQueue::class);
        }
        // ZFY-F5: the pages post Symfony forms; without form CSRF protection their POSTs would be unprotected.
        Requirement::check(!$container->hasDefinition(DnsKitController::class) || $container->has('form.type_extension.csrf'), 'nowo_dns_kit.ui.enabled needs CSRF protection on forms (framework.csrf_protection and framework.form.csrf_protection, symfony/security-csrf).');
        if ($container->hasDefinition(ServiceDefinitions::GUARD_CHECKER) && !$container->has('event_dispatcher')) {
            $container->removeDefinition(ServiceDefinitions::GUARD_CHECKER);
            $container->setAlias(ServiceDefinitions::GUARD_CHECKER, DnsAccessCheckerInterface::class);
        }
        $this->auditSink($container);
    }

    /**
     * The AuditKit sink switch.
     */
    private function auditSink(ContainerBuilder $container): void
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

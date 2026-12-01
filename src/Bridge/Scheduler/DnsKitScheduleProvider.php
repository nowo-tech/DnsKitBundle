<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Bridge\Scheduler;

use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * The schedule `nowo_dns_kit` (`refresh.scheduler.enabled: true`; contract section 9.1, Beacon: every 6 hours): one
 * {@see RefreshAllDnsConnections} on the configured cron expression. Consume it with
 * `bin/console messenger:consume scheduler_nowo_dns_kit` next to the transport of the refresh messages.
 */
final readonly class DnsKitScheduleProvider implements ScheduleProviderInterface
{
    /** The schedule name. */
    public const NAME = 'nowo_dns_kit';

    /**
     * @param string $cron the cron expression (`refresh.scheduler.cron`)
     */
    public function __construct(private string $cron)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function getSchedule(): Schedule
    {
        return (new Schedule())->add(RecurringMessage::cron($this->cron, new RefreshAllDnsConnections()));
    }
}

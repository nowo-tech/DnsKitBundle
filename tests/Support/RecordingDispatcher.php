<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Tests\Support;

use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * A PSR-14 dispatcher that keeps every event.
 */
final class RecordingDispatcher implements EventDispatcherInterface
{
    /** @var list<object> */
    public array $events = [];

    public function dispatch(object $event): object
    {
        $this->events[] = $event;

        return $event;
    }
}

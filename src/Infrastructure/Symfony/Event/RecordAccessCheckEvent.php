<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Symfony\Event;

/**
 * {@see DnsKitEvents::RECORD_ACCESS_CHECK}: a person check about a record of a zone (edit, delete).
 */
final class RecordAccessCheckEvent extends DnsAccessCheckEvent
{
    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return DnsKitEvents::RECORD_ACCESS_CHECK;
    }
}

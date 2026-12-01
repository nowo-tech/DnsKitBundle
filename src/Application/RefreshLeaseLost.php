<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Application;

use RuntimeException;

/**
 * A refresh run found its lease taken over by another run (it had expired), or its connection no longer active
 * (`$connectionGone`, removed or invalid during the run): the run stops writing at once.
 *
 * @internal
 */
final class RefreshLeaseLost extends RuntimeException
{
    /**
     * A static message.
     */
    public function __construct(public readonly bool $connectionGone = false)
    {
        parent::__construct($connectionGone ? 'The connection of the refresh is no longer active.' : 'The refresh lease was taken over by another run.');
    }
}

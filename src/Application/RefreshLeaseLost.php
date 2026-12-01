<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Application;

use RuntimeException;

/**
 * A refresh run found its lease taken over by another run (it had expired): the run stops writing at once.
 *
 * @internal
 */
final class RefreshLeaseLost extends RuntimeException
{
    /**
     * A static message.
     */
    public function __construct()
    {
        parent::__construct('The refresh lease was taken over by another run.');
    }
}

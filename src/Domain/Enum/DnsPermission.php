<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Enum;

/**
 * The host permissions the access checker answers (deny by default).
 */
enum DnsPermission: string
{
    case View              = 'view';
    case Create            = 'create';
    case Edit              = 'edit';
    case Delete            = 'delete';
    case ManageConnections = 'manage_connections';
}

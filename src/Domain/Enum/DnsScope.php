<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Enum;

/**
 * The provider permissions the kit cares about (contract section 5.3).
 */
enum DnsScope: string
{
    case ZoneRead         = 'zone_read';
    case ZoneEdit         = 'zone_edit';
    case DnsRead          = 'dns_read';
    case DnsEdit          = 'dns_edit';
    case ZoneSettingsRead = 'zone_settings_read';
    case RegistrarRead    = 'registrar_read';
    case AccountRead      = 'account_read';
}

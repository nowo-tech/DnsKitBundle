<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Enum;

/**
 * Why an optional zone enrichment (SSL mode, registrar expiry) is null (Q-DNS-8).
 */
enum EnrichmentGap: string
{
    case ScopeMissing = 'scope_missing';
    case NotAvailable = 'not_available';
    case Failed       = 'failed';
}

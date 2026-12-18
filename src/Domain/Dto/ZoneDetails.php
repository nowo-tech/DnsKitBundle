<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Dto;

use DateTimeImmutable;
use Nowo\DnsKitBundle\Domain\Enum\EnrichmentGap;
use Nowo\DnsKitBundle\Domain\Enum\SslMode;

/**
 * A zone with its optional enrichments (contract F3, Q-DNS-8): the SSL mode and the registrar expiry, each null with
 * a reason in {@see self::$gaps} (`ssl_mode`, `registrar_expires_on`) when the token lacks the scope or the value is
 * not available.
 */
final readonly class ZoneDetails
{
    /** Gap key of the SSL mode. */
    public const SSL_MODE = 'ssl_mode';

    /** Gap key of the registrar expiry. */
    public const REGISTRAR_EXPIRES_ON = 'registrar_expires_on';

    /**
     * @param array<string, EnrichmentGap> $gaps
     * @param list<SnapshotWarning> $warnings what the refresh of the zone left out (0.3.1: sections unavailable for
     *                                        lack of permission, skipped records), kept with the zone's snapshot
     */
    public function __construct(
        public Zone $zone,
        public ?SslMode $sslMode,
        public ?DateTimeImmutable $registrarExpiresOn,
        public array $gaps,
        public array $warnings = [],
    ) {
    }
}

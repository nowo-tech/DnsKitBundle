<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Enum;

/**
 * Why a refresh was requested (contract section 9.1): a person's *Refresh* action, a write's follow-up, the schedule,
 * or a request made while a run was already going on.
 */
enum RefreshReason: string
{
    case Manual   = 'manual';
    case Write    = 'write';
    case Schedule = 'schedule';
    case FollowUp = 'follow_up';
}

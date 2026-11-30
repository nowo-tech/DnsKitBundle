<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Application;

use Nowo\DnsKitBundle\Domain\Dto\DnsRecord;
use Nowo\DnsKitBundle\Domain\Dto\ProviderCapabilities;
use Nowo\DnsKitBundle\Domain\Dto\RecordInput;
use Nowo\DnsKitBundle\Domain\Dto\RecordPatch;
use Nowo\DnsKitBundle\Domain\Enum\RecordType;
use Nowo\DnsKitBundle\Domain\Exception\DnsValidationException;
use Nowo\DnsKitBundle\Domain\Value\Priority;
use Nowo\DnsKitBundle\Domain\Value\RecordContent;
use Nowo\DnsKitBundle\Domain\Value\Ttl;
use Nowo\DnsKitBundle\Domain\Value\ZoneName;

use function mb_strlen;
use function preg_match;

/**
 * Checks a record input or patch against the provider's capabilities before any call (contract section 11.1): type
 * supported, TTL automatic or at least the provider minimum, `proxied` explicit for proxiable types when the provider
 * proxies and absent otherwise (Q-DNS-4), priority present exactly for MX / SRV, SRV names `_service._proto.name`,
 * the name inside the zone, and a plain comment of at most 100 characters.
 */
final class RecordRules
{
    /** Longest comment in characters (to verify against the Cloudflare docs). */
    public const MAX_COMMENT = 100;

    /**
     * Validates a new record.
     *
     * @throws DnsValidationException
     */
    public static function input(RecordInput $input, ProviderCapabilities $capabilities, ?ZoneName $zone): void
    {
        $type = $input->type;
        if (!$capabilities->supports($type)) {
            throw new DnsValidationException('type_unsupported');
        }
        if ($zone instanceof ZoneName && !$input->name->belongsTo($zone)) {
            throw new DnsValidationException('record_name_outside_zone');
        }
        if ($type === RecordType::SRV && !$input->name->isServiceName()) {
            throw new DnsValidationException('srv_name_invalid');
        }
        self::ttl($input->ttl, $capabilities);
        self::proxied($type, $input->proxied, $capabilities, true);
        if ($type->needsPriority() !== ($input->priority instanceof Priority)) {
            throw new DnsValidationException($type->needsPriority() ? 'priority_required' : 'priority_not_allowed');
        }
        self::comment($input->comment);
    }

    /**
     * Validates a change of an existing record.
     *
     * @throws DnsValidationException
     */
    public static function patch(RecordPatch $patch, DnsRecord $current, ProviderCapabilities $capabilities): void
    {
        if ($patch->isEmpty()) {
            throw new DnsValidationException('patch_empty');
        }
        if ($patch->content instanceof RecordContent && $patch->content->type !== $current->type) {
            throw new DnsValidationException('type_immutable');
        }
        if ($patch->ttl instanceof Ttl) {
            self::ttl($patch->ttl, $capabilities);
        }
        if ($patch->proxied !== null) {
            self::proxied($current->type, $patch->proxied, $capabilities, false);
        }
        if ($patch->priority instanceof Priority && !$current->type->needsPriority()) {
            throw new DnsValidationException('priority_not_allowed');
        }
        self::comment($patch->comment);
    }

    private static function ttl(Ttl $ttl, ProviderCapabilities $capabilities): void
    {
        if (!$ttl->isAutomatic() && $ttl->seconds < $capabilities->minTtl) {
            throw new DnsValidationException('ttl_out_of_range');
        }
    }

    private static function proxied(RecordType $type, ?bool $proxied, ProviderCapabilities $capabilities, bool $required): void
    {
        $proxiable = $capabilities->proxying && $type->isProxiable();
        if (!$proxiable && $proxied !== null) {
            throw new DnsValidationException('proxied_not_allowed');
        }
        if ($required && $proxiable && $proxied === null) {
            throw new DnsValidationException('proxied_required');
        }
    }

    private static function comment(?string $comment): void
    {
        if ($comment !== null && (preg_match('//u', $comment) !== 1 || mb_strlen($comment, 'UTF-8') > self::MAX_COMMENT || preg_match('/[\p{Cc}\p{Cf}]/u', $comment) === 1)) {
            throw new DnsValidationException('comment_invalid');
        }
    }
}

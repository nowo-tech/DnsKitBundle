<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Dto;

use Nowo\DnsKitBundle\Domain\Value\ContentFingerprint;
use Nowo\DnsKitBundle\Domain\Value\Priority;
use Nowo\DnsKitBundle\Domain\Value\RecordContent;
use Nowo\DnsKitBundle\Domain\Value\Ttl;

/**
 * The values of a record as events and audit carry them (Q-DNS-6): TTL, proxied, priority, and the content in clear,
 * except TXT, which is always replaced by its `sha256:` fingerprint.
 */
final readonly class DnsRecordValues
{
    /**
     * Use {@see self::of()}.
     */
    public function __construct(
        public ?string $content,
        public ?string $contentFingerprint,
        public int $ttl,
        public ?bool $proxied,
        public ?int $priority,
    ) {
    }

    /**
     * The values of a content (TXT fingerprinted).
     */
    public static function of(RecordContent $content, Ttl $ttl, ?bool $proxied, ?Priority $priority): self
    {
        $sensitive = $content->isSensitive();

        return new self(
            $sensitive ? null : $content->value,
            $sensitive ? (new ContentFingerprint($content->value))->value : null,
            $ttl->seconds,
            $proxied,
            $priority?->value,
        );
    }

    /**
     * As a plain array (audit).
     *
     * @return array{content: ?string, content_fingerprint: ?string, ttl: int, proxied: ?bool, priority: ?int}
     */
    public function toArray(): array
    {
        return ['content' => $this->content, 'content_fingerprint' => $this->contentFingerprint, 'ttl' => $this->ttl, 'proxied' => $this->proxied, 'priority' => $this->priority];
    }
}

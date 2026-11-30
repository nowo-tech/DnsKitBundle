<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Dto;

use Nowo\DnsKitBundle\Domain\Value\Priority;
use Nowo\DnsKitBundle\Domain\Value\RecordContent;
use Nowo\DnsKitBundle\Domain\Value\Ttl;

/**
 * A change of an existing record (Beacon FR-009): content, TTL, proxied, priority and comment; null leaves a field
 * as it is. The type and the name are immutable (delete and create instead). `clearComment` removes the comment.
 */
final readonly class RecordPatch
{
    /**
     * Holds the patch.
     */
    public function __construct(
        public ?RecordContent $content = null,
        public ?Ttl $ttl = null,
        public ?bool $proxied = null,
        public ?Priority $priority = null,
        public ?string $comment = null,
        public bool $clearComment = false,
    ) {
    }

    /**
     * Whether the patch changes nothing.
     */
    public function isEmpty(): bool
    {
        return !$this->content instanceof RecordContent && !$this->ttl instanceof Ttl && $this->proxied === null && !$this->priority instanceof Priority && $this->comment === null && !$this->clearComment;
    }
}

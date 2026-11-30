<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Domain\Settings;

/**
 * One declared setting (REQ-RUNTIME-004 rule 5): its key under `nowo_dns_kit`, type, default, whether it is secret,
 * whether it is env-only (never read from a database), and its allowed range or values.
 */
final readonly class SettingDefinition
{
    /** Integer setting. */
    public const INT = 'int';

    /** Boolean setting. */
    public const BOOL = 'bool';

    /** One of a list of values. */
    public const ENUM = 'enum';

    /** Map, list or service id (bootstrap). */
    public const OTHER = 'other';

    /**
     * @param list<string> $choices allowed values of an enum setting
     */
    public function __construct(
        public string $key,
        public string $type,
        public int|bool|string|null $default,
        public bool $secret,
        public bool $envOnly,
        public ?int $min = null,
        public ?int $max = null,
        public array $choices = [],
        public string $description = '',
    ) {
    }

    /**
     * Whether a host may serve it from a database (not env-only).
     */
    public function isRuntime(): bool
    {
        return !$this->envOnly;
    }
}

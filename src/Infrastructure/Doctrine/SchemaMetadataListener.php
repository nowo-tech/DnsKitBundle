<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Doctrine;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Doctrine\ORM\Mapping\ClassMetadata;

use function str_starts_with;

/**
 * Completes the bundle's mapping when Doctrine loads it (contract section 6.1): the table and index names get the
 * configured prefix (REQ-ORM-002), and on MySQL / MariaDB the exact-key columns (ids, tenant, provider, label key,
 * key id, statuses, provider ids, idempotency key, hashes, actors) are binary NO PAD (`utf8mb4_0900_bin` /
 * `utf8mb4_nopad_bin`), so `ORG-1` never matches `org-1` or `ORG-1 ` (REQ-SEC-006). PostgreSQL and SQLite compare
 * exactly by default. Schema tools and a host's drift gate therefore see the tables exactly as the bundle creates them.
 */
final readonly class SchemaMetadataListener
{
    /** Namespace of the bundle's entities (`Entity\` and, from 0.2.0, `SnapshotEntity\`). */
    private const ENTITY_NAMESPACE = 'Nowo\\DnsKitBundle\\Infrastructure\\Doctrine\\';

    /** Exact-key columns (by field name). */
    private const EXACT_FIELDS = [
        'id', 'tenantId', 'provider', 'labelKey', 'tokenKeyId', 'providerTokenId', 'tokenStatus', 'status', 'createdBy', 'updatedBy',
        'connectionId', 'action', 'providerZoneId', 'providerRecordId', 'recordType', 'idempotencyKey', 'requestHash', 'outcome', 'errorCode', 'flag', 'actorId',
        'zoneSnapshotId', 'nameKey', 'accountId', 'leaseHolder', 'lastErrorCode',
    ];

    /**
     * @param string $prefix the table prefix (`doctrine.table_prefix`)
     */
    public function __construct(private string $prefix)
    {
    }

    /**
     * Applies the prefix and the collations to the bundle's entities.
     */
    public function loadClassMetadata(LoadClassMetadataEventArgs $args): void
    {
        $metadata = $args->getClassMetadata();
        if (!str_starts_with($metadata->getName(), self::ENTITY_NAMESPACE)) {
            return;
        }
        $this->prefix($metadata);

        $platform = $args->getObjectManager()->getConnection()->getDatabasePlatform();
        if (!$platform instanceof AbstractMySQLPlatform) {
            return;
        }
        $collation = $platform instanceof MariaDBPlatform ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin';
        foreach (self::EXACT_FIELDS as $field) {
            if (isset($metadata->fieldMappings[$field])) {
                $metadata->fieldMappings[$field]->options = ['charset' => 'utf8mb4', 'collation' => $collation] + ($metadata->fieldMappings[$field]->options ?? []);
            }
        }
    }

    /**
     * Prefixes the table, index and unique-constraint names.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function prefix(ClassMetadata $metadata): void
    {
        $table         = $metadata->table;
        $table['name'] = $this->prefix . $metadata->getTableName();
        foreach (['indexes', 'uniqueConstraints'] as $kind) {
            $renamed = [];
            foreach ($table[$kind] ?? [] as $name => $definition) {
                $renamed[$this->prefix . $name] = $definition;
            }
            if ($renamed !== []) {
                $table[$kind] = $renamed;
            }
        }
        $metadata->table = $table;
    }
}

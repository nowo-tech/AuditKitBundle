<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;

/**
 * Since 2.3: the three DBAL tables of the hash chain, named with the configured prefix (default `nowo_audit_`).
 *
 * - `<prefix>seal`: one row per sealed action log row. `chain_seq` (bigint, primary key, 1, 2, 3, … without gaps),
 *   `action_log_id` (bigint, unique; no foreign key: a seal row outlives its log row), `prev_hash` / `row_hash`
 *   (char 64, lowercase hex), `row_salt` (char 64 hex, null once redacted or when no personal field is configured),
 *   `pii_digest` (char 64 hex, nullable), `algo` (string 8, `v1`), `sealed_at`, `redacted_at` (nullable).
 * - `<prefix>checkpoint`: `id`, `up_to_seq`, `head_hash`, `row_count`, `reason` (string 64), `actor` (string 191,
 *   nullable), `created_at`.
 * - `<prefix>anchor`: `id`, `head_seq`, `head_hash`, `row_count`, `algo`, `created_at`, `signature` (text, base64),
 *   `key_id`, `signature_algorithm` (nullable).
 *
 * The bundle adds them to the schema generated from the mapping of the action log's entity manager
 * (`doctrine:migrations:diff`); hosts that build their schema otherwise call {@see self::addTo()}.
 *
 * @since 2.3.0
 */
final readonly class SealSchema
{
    public const DEFAULT_PREFIX = 'nowo_audit_';

    public function __construct(private string $prefix = self::DEFAULT_PREFIX)
    {
    }

    public function sealTable(): string
    {
        return $this->prefix . 'seal';
    }

    public function checkpointTable(): string
    {
        return $this->prefix . 'checkpoint';
    }

    public function anchorTable(): string
    {
        return $this->prefix . 'anchor';
    }

    /** Adds the tables that the schema does not have yet. */
    public function addTo(Schema $schema): void
    {
        if (!$schema->hasTable($this->sealTable())) {
            $seal = $schema->createTable($this->sealTable());
            $seal->addColumn('chain_seq', Types::BIGINT);
            $seal->addColumn('action_log_id', Types::BIGINT);
            $seal->addColumn('prev_hash', Types::STRING, ['length' => 64, 'fixed' => true]);
            $seal->addColumn('row_hash', Types::STRING, ['length' => 64, 'fixed' => true]);
            $seal->addColumn('row_salt', Types::STRING, ['length' => 64, 'fixed' => true, 'notnull' => false]);
            $seal->addColumn('pii_digest', Types::STRING, ['length' => 64, 'fixed' => true, 'notnull' => false]);
            $seal->addColumn('algo', Types::STRING, ['length' => 8]);
            $seal->addColumn('sealed_at', Types::DATETIME_IMMUTABLE);
            $seal->addColumn('redacted_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
            $seal->setPrimaryKey(['chain_seq']);
            $seal->addUniqueIndex(['action_log_id'], $this->prefix . 'seal_log_uniq');
        }

        if (!$schema->hasTable($this->checkpointTable())) {
            $checkpoint = $schema->createTable($this->checkpointTable());
            $checkpoint->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
            $checkpoint->addColumn('up_to_seq', Types::BIGINT);
            $checkpoint->addColumn('head_hash', Types::STRING, ['length' => 64, 'fixed' => true]);
            $checkpoint->addColumn('row_count', Types::BIGINT);
            $checkpoint->addColumn('reason', Types::STRING, ['length' => 64]);
            $checkpoint->addColumn('actor', Types::STRING, ['length' => 191, 'notnull' => false]);
            $checkpoint->addColumn('created_at', Types::DATETIME_IMMUTABLE);
            $checkpoint->setPrimaryKey(['id']);
        }

        if (!$schema->hasTable($this->anchorTable())) {
            $anchor = $schema->createTable($this->anchorTable());
            $anchor->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
            $anchor->addColumn('head_seq', Types::BIGINT);
            $anchor->addColumn('head_hash', Types::STRING, ['length' => 64, 'fixed' => true]);
            $anchor->addColumn('row_count', Types::BIGINT);
            $anchor->addColumn('algo', Types::STRING, ['length' => 8]);
            $anchor->addColumn('created_at', Types::DATETIME_IMMUTABLE);
            $anchor->addColumn('signature', Types::TEXT, ['notnull' => false]);
            $anchor->addColumn('key_id', Types::STRING, ['length' => 191, 'notnull' => false]);
            $anchor->addColumn('signature_algorithm', Types::STRING, ['length' => 32, 'notnull' => false]);
            $anchor->setPrimaryKey(['id']);
            $anchor->addIndex(['created_at'], $this->prefix . 'anchor_created_idx');
        }
    }
}

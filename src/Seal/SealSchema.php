<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;

/**
 * Since 2.3: the DBAL tables of the hash chain, named with the configured prefix (default `nowo_audit_`).
 *
 * - `<prefix>seal`: one entry per chain position. `chain_seq` (bigint, primary key, 1, 2, 3, … without gaps), `kind`
 *   (`row`, `checkpoint` or `redaction`), `action_log_id` (bigint, unique, set for `row` entries only; no foreign key: a
 *   seal row outlives its log row), `prev_hash` / `row_hash` (char 64, lowercase hex), `row_salt` (char 64 hex, null
 *   once redacted or when no personal field is configured), `pii_digest` (char 64 hex, nullable), `algo` (`v1`),
 *   `sealed_at`, `redacted_at` (nullable), `redacted_by` / `pruned_by` (bigint, nullable: the `chain_seq` of the
 *   redaction / checkpoint entry that names this row), and for checkpoint / redaction entries `entry_reason`,
 *   `entry_actor`, `entry_up_to`, `signature` (base64) and `key_id`.
 * - `<prefix>anchor`: `id`, `head_seq`, `head_hash`, `row_count`, `checkpoint_count`, `redaction_count`, `algo`,
 *   `created_at`, `signature` (base64), `key_id`, `signature_algorithm` (nullable).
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
            $seal->addColumn('kind', Types::STRING, ['length' => 16, 'default' => SealAlgorithm::KIND_ROW]);
            $seal->addColumn('action_log_id', Types::BIGINT, ['notnull' => false]);
            $seal->addColumn('prev_hash', Types::STRING, ['length' => 64, 'fixed' => true]);
            $seal->addColumn('row_hash', Types::STRING, ['length' => 64, 'fixed' => true]);
            $seal->addColumn('row_salt', Types::STRING, ['length' => 64, 'fixed' => true, 'notnull' => false]);
            $seal->addColumn('pii_digest', Types::STRING, ['length' => 64, 'fixed' => true, 'notnull' => false]);
            $seal->addColumn('algo', Types::STRING, ['length' => 8]);
            $seal->addColumn('sealed_at', Types::DATETIME_IMMUTABLE);
            $seal->addColumn('redacted_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
            $seal->addColumn('redacted_by', Types::BIGINT, ['notnull' => false]);
            $seal->addColumn('pruned_by', Types::BIGINT, ['notnull' => false]);
            $seal->addColumn('entry_reason', Types::STRING, ['length' => 64, 'notnull' => false]);
            $seal->addColumn('entry_actor', Types::STRING, ['length' => 191, 'notnull' => false]);
            $seal->addColumn('entry_up_to', Types::BIGINT, ['notnull' => false]);
            $seal->addColumn('signature', Types::TEXT, ['notnull' => false]);
            $seal->addColumn('key_id', Types::STRING, ['length' => 191, 'notnull' => false]);
            $seal->setPrimaryKey(['chain_seq']);
            $seal->addUniqueIndex(['action_log_id'], $this->prefix . 'seal_log_uniq');
            $seal->addIndex(['kind', 'chain_seq'], $this->prefix . 'seal_kind_idx');
            $seal->addIndex(['pruned_by', 'chain_seq'], $this->prefix . 'seal_pruned_idx');
            $seal->addIndex(['redacted_by', 'chain_seq'], $this->prefix . 'seal_redacted_idx');
        }

        if (!$schema->hasTable($this->anchorTable())) {
            $anchor = $schema->createTable($this->anchorTable());
            $anchor->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
            $anchor->addColumn('head_seq', Types::BIGINT);
            $anchor->addColumn('head_hash', Types::STRING, ['length' => 64, 'fixed' => true]);
            $anchor->addColumn('row_count', Types::BIGINT);
            $anchor->addColumn('checkpoint_count', Types::BIGINT);
            $anchor->addColumn('redaction_count', Types::BIGINT);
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

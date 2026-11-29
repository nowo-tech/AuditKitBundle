<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Dbal;

use Doctrine\DBAL\ParameterType;
use Nowo\AuditKitBundle\Seal\AuditChainReaderInterface;
use Nowo\AuditKitBundle\Seal\AuditCheckpoint;
use Nowo\AuditKitBundle\Seal\ChainAnchor;
use Nowo\AuditKitBundle\Seal\ChainHead;
use Nowo\AuditKitBundle\Seal\SealRecord;

/**
 * Since 2.3: DBAL read side of the chain.
 *
 * @since 2.3.0
 */
final readonly class DbalAuditChainReader implements AuditChainReaderInterface
{
    public function __construct(
        private SealStore $store,
        private ?int $startAfterId = null,
    ) {
    }

    public function enabled(): bool
    {
        return true;
    }

    public function head(): ChainHead
    {
        return $this->store->head($this->store->table()->connection);
    }

    public function unsealedCount(): int
    {
        $table  = $this->store->table();
        $sql    = 'SELECT COUNT(*) FROM ' . $table->table . ' l LEFT JOIN ' . $this->store->schema()->sealTable() . ' s ON s.action_log_id = l.' . $table->idColumn . ' WHERE s.chain_seq IS NULL';
        $params = [];
        if ($this->startAfterId !== null) {
            $sql .= ' AND l.' . $table->idColumn . ' > ?';
            $params[] = $this->startAfterId;
        }

        return (int) $table->connection->fetchOne($sql, $params);
    }

    public function sealOf(int $actionLogId): ?SealRecord
    {
        $row = $this->store->table()->connection->fetchAssociative(
            'SELECT chain_seq, action_log_id, prev_hash, row_hash, pii_digest, algo, sealed_at, redacted_at FROM ' . $this->store->schema()->sealTable() . ' WHERE action_log_id = ?',
            [$actionLogId],
            [ParameterType::INTEGER],
        );

        if ($row === false) {
            return null;
        }

        return new SealRecord(
            (int) $row['chain_seq'],
            (int) $row['action_log_id'],
            (string) $row['prev_hash'],
            (string) $row['row_hash'],
            $row['pii_digest'] === null ? null : (string) $row['pii_digest'],
            (string) $row['algo'],
            SealStore::readTimestamp($row['sealed_at']) ?? $this->store->now(),
            SealStore::readTimestamp($row['redacted_at']),
        );
    }

    public function latestCheckpoint(): ?AuditCheckpoint
    {
        return $this->store->latestCheckpoint($this->store->table()->connection);
    }

    public function checkpoints(int $limit = 20): array
    {
        return $this->store->checkpoints($this->store->table()->connection, $limit);
    }

    public function latestAnchor(): ?ChainAnchor
    {
        return $this->store->latestAnchor($this->store->table()->connection);
    }
}

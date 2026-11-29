<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Dbal;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDB1060Platform;
use Doctrine\DBAL\Platforms\MySQL80Platform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Nowo\AuditKitBundle\Seal\AuditSealerInterface;
use Nowo\AuditKitBundle\Seal\CanonicalForm;
use Nowo\AuditKitBundle\Seal\ChainHead;
use Nowo\AuditKitBundle\Seal\SealAlgorithm;
use Nowo\AuditKitBundle\Seal\SealLockedException;
use Nowo\AuditKitBundle\Seal\SealRunResult;
use Nowo\TransactionDoctrine\TransientFailureClassifier;
use Nowo\TransactionDoctrine\TransientFailureKind;
use Symfony\Component\Lock\LockInterface;
use Throwable;

use function array_fill;
use function array_map;
use function bin2hex;
use function count;
use function implode;
use function intval;
use function max;
use function min;
use function random_bytes;

use const PHP_INT_MIN;

/**
 * Since 2.3: DBAL sealer. See docs/SEALING.md, "Sealing".
 *
 * Each batch runs in one transaction: the candidate ids (log rows without a seal row), then a locking re-read of those
 * rows (`FOR UPDATE SKIP LOCKED` where the platform has it), so a row that an eraser is rewriting is left for the next
 * run instead of being sealed with its old values; then one multi-row INSERT.
 *
 * @since 2.3.0
 */
final readonly class DbalAuditSealer implements AuditSealerInterface
{
    public function __construct(
        private SealStore $store,
        private SealLock $lock,
        private int $batchSize = 500,
        private int $settleSeconds = 2,
        private int $lookbackIds = 10000,
        private ?int $startAfterId = null,
        private int $futureGraceSeconds = DbalAuditChainVerifier::DEFAULT_UNSEALED_GRACE,
    ) {
    }

    public function seal(?int $limit = null): SealRunResult
    {
        $lock  = $this->lock->tryAcquire();
        $table = $this->store->table();
        if (!$lock instanceof LockInterface) {
            $head = $this->store->head($table->connection);

            return new SealRunResult(0, $head->chainSeq, $head->hash, true);
        }

        try {
            return $this->sealLocked($table, $lock, $limit);
        } finally {
            $lock->release();
        }
    }

    private function sealLocked(ActionLogTable $table, LockInterface $lock, ?int $limit): SealRunResult
    {
        $connection = $table->connection;
        $head       = $this->store->head($connection);
        $maxLogId   = $this->store->highestSealedLogId($connection);
        $sealed     = 0;

        while ($limit === null || $sealed < $limit) {
            $size = $limit === null ? $this->batchSize : min($this->batchSize, $limit - $sealed);
            try {
                [$head, $count, $batchMax, $candidates] = $connection->transactional(
                    fn (Connection $connection): array => $this->sealBatch($table, $head, $maxLogId, $size),
                );
            } catch (UniqueConstraintViolationException $conflict) {
                throw new SealLockedException(1, 'Another sealer committed the same chain position: this batch was rolled back.', $sealed > 0, $conflict);
            } catch (Throwable $failure) {
                if ((new TransientFailureClassifier())->classify($failure) instanceof TransientFailureKind && !$connection->isTransactionActive()) {
                    throw new SealLockedException(1, 'The sealer met a database lock conflict: this batch was rolled back.', $sealed > 0, $failure);
                }

                throw $failure;
            }

            $sealed += $count;
            $maxLogId = $batchMax ?? $maxLogId;
            $lock->refresh();

            if ($count === 0 || $candidates < $size) {
                break;
            }
        }

        return new SealRunResult($sealed, $head->chainSeq, $head->hash);
    }

    /**
     * @return array{ChainHead, int, int|null, int} new head, rows sealed, highest log id sealed, candidates found
     */
    private function sealBatch(ActionLogTable $table, ChainHead $head, ?int $maxLogId, int $size): array
    {
        $connection = $table->connection;
        $platform   = $table->platform;
        $sealTable  = $this->store->schema()->sealTable();

        $where  = ['s.chain_seq IS NULL'];
        $params = [];
        $types  = [];
        $floor  = $maxLogId === null ? $this->startAfterId : max($this->startAfterId ?? PHP_INT_MIN, $maxLogId - $this->lookbackIds);
        if ($floor !== null) {
            $where[]  = 'l.' . $table->idColumn . ' > ?';
            $params[] = $floor;
            $types[]  = ParameterType::INTEGER;
        }

        if ($table->createdAtColumn !== null) {
            // created_at holds the application's wall clock: compare with the clock as the application sees it. Rows
            // dated further in the future than the grace period are sealed at once instead of waiting forever.
            $now      = $this->store->clockNow();
            $format   = $platform->getDateTimeFormatString();
            $where[]  = '(l.' . $table->createdAtColumn . ' <= ? OR l.' . $table->createdAtColumn . ' > ? OR l.' . $table->createdAtColumn . ' IS NULL)';
            $params[] = $now->modify('-' . $this->settleSeconds . ' seconds')->format($format);
            $params[] = $now->modify('+' . $this->futureGraceSeconds . ' seconds')->format($format);
            $types[]  = ParameterType::STRING;
            $types[]  = ParameterType::STRING;
        }

        $ids = $connection->fetchFirstColumn($platform->modifyLimitQuery(
            'SELECT l.' . $table->idColumn . ' FROM ' . $table->table . ' l LEFT JOIN ' . $sealTable . ' s ON s.action_log_id = l.' . $table->idColumn
            . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY l.' . $table->idColumn . ' ASC',
            $size,
        ), $params, $types);

        if ($ids === []) {
            return [$head, 0, null, 0];
        }

        $rows = $connection->fetchAllAssociative(
            'SELECT ' . $table->selectList() . ' FROM ' . $table->table . ' l WHERE l.' . $table->idColumn . ' IN (?) ORDER BY l.' . $table->idColumn . ' ASC' . $this->lockingClause($platform),
            [array_map(intval(...), $ids)],
            [ArrayParameterType::INTEGER],
        );

        $personal = $table->hasPersonalFields();
        $now      = SealStore::timestampParameter($this->store->now(), $platform);
        $values   = [];
        $maxId    = null;
        foreach ($rows as $row) {
            $logId            = (int) $row[ActionLogTable::ID_ALIAS];
            [$plain, $person] = $table->maps($row);
            $salt             = $personal ? bin2hex(random_bytes(SealAlgorithm::SALT_BYTES)) : null;
            $digest           = $salt === null ? null : CanonicalForm::piiDigest($salt, $person);
            $seq              = $head->chainSeq + 1;
            $hash             = CanonicalForm::rowHash($head->hash, CanonicalForm::row($seq, $logId, $plain, $digest));
            $values[]         = $seq;
            $values[]         = SealAlgorithm::KIND_ROW;
            $values[]         = $logId;
            $values[]         = $head->hash;
            $values[]         = $hash;
            $values[]         = $salt;
            $values[]         = $digest;
            $values[]         = SealAlgorithm::V1;
            $values[]         = $now;
            $head             = new ChainHead($seq, $hash, $logId, null);
            $maxId            = max($maxId ?? $logId, $logId);
        }

        if ($values !== []) {
            $connection->executeStatement(
                'INSERT INTO ' . $sealTable . ' (chain_seq, kind, action_log_id, prev_hash, row_hash, row_salt, pii_digest, algo, sealed_at) VALUES '
                . implode(', ', array_fill(0, count($rows), '(?, ?, ?, ?, ?, ?, ?, ?, ?)')),
                $values,
            );
        }

        return [$head, count($rows), $maxId, count($ids)];
    }

    /** Locking read that skips rows other transactions hold (erasers), where the platform supports it. */
    private function lockingClause(AbstractPlatform $platform): string
    {
        if ($platform instanceof PostgreSQLPlatform || $platform instanceof MySQL80Platform || $platform instanceof MariaDB1060Platform) {
            return ' FOR UPDATE SKIP LOCKED';
        }

        // Older MySQL / MariaDB lock without skipping; SQLite serialises writers and needs no clause.
        return $platform instanceof AbstractMySQLPlatform ? ' FOR UPDATE' : '';
    }
}

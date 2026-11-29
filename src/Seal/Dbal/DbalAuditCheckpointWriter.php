<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Dbal;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use Nowo\AuditKitBundle\Seal\AuditCheckpoint;
use Nowo\AuditKitBundle\Seal\AuditCheckpointWriterInterface;
use Nowo\AuditKitBundle\Seal\AuditSealKeyProviderInterface;
use Nowo\AuditKitBundle\Seal\SealActivation;
use Nowo\AuditKitBundle\Seal\SealAlgorithm;
use Nowo\AuditKitBundle\Seal\SealLockedException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\LockInterface;

use function array_map;
use function intval;
use function mb_substr;
use function strlen;

/**
 * Since 2.3: DBAL checkpoint writer, under the seal lock. See docs/SEALING.md, "Checkpoints and pruning".
 *
 * Since 2.4.0 the production guard ({@see SealActivation::assertSigned()}) runs before the host delete when a sealed row
 * is still in the action log (the delete could remove it; since 2.4.1 a chain whose sealed rows are all gone, such as
 * an empty one, does not trigger it), and before an entry is appended.
 *
 * @since 2.3.0
 */
final readonly class DbalAuditCheckpointWriter implements AuditCheckpointWriterInterface
{
    public const LOCK_LOST = 'The seal lock expired while the rows were deleted: they may be deleted but are not recorded. Run "nowo:audit-kit:verify --from=1" first and check that the only missing rows are the ones this delete removed, then record them with a checkpoint without a delete (it approves every row missing at that moment).';

    public function __construct(
        private SealStore $store,
        private SealLock $lock,
        private ?AuditSealKeyProviderInterface $keys = null,
        private ?SealActivation $activation = null,
    ) {
    }

    public function checkpoint(string $reason, int|string|null $actor = null, ?callable $delete = null): ?AuditCheckpoint
    {
        if ($reason === '' || strlen($reason) > 64) {
            throw new InvalidArgumentException('The checkpoint reason must be 1 to 64 bytes long.');
        }

        $lock = $this->lock->acquire();
        try {
            $table      = $this->store->table();
            $actorValue = $actor === null ? null : mb_substr((string) $actor, 0, 191);

            $alreadyMissing = [];
            if ($delete !== null) {
                $headSeq = $this->store->head($table->connection)->chainSeq;
                if ($this->hasLiveSealedRow($table)) {
                    // Production guard before the delete: it could remove a sealed row that must then be recorded.
                    // Fails closed: the delete is opaque, so any sealed row still in the log counts as at risk.
                    $this->activation?->assertSigned();
                }
                // Rows missing before the delete were not removed by it: they stay unexcused.
                $alreadyMissing = $this->missingUnmarked($table, $headSeq);
                $delete(function () use ($lock): void {
                    $this->ensureHeld($lock);
                });
                $this->ensureHeld($lock);
            }

            // @igor-ignore - transactional() only runs the closure; appendEntry() writes to the database, SealStore holds no state.
            return $table->connection->transactional(function (Connection $connection) use ($table, $reason, $actorValue, $alreadyMissing, $delete): ?AuditCheckpoint {
                $head  = $this->store->head($connection);
                $entry = $head->chainSeq + 1;

                $sql    = 'UPDATE ' . $this->store->schema()->sealTable() . ' SET pruned_by = ? WHERE ' . $this->missingCondition($table);
                $params = [$entry, $head->chainSeq];
                $types  = [ParameterType::INTEGER, ParameterType::INTEGER];
                if ($alreadyMissing !== []) {
                    $sql .= ' AND chain_seq NOT IN (?)';
                    $params[] = $alreadyMissing;
                    $types[]  = ArrayParameterType::INTEGER;
                }

                $pruned = (int) $connection->executeStatement($sql, $params, $types);
                if ($delete !== null && $pruned === 0) {
                    return null;
                }

                $this->activation?->assertSigned();
                // @igor-ignore - transactional() only runs the closure; appendEntry() writes to the database, SealStore holds no state.
                $written = $this->store->appendEntry($connection, $head, SealAlgorithm::KIND_CHECKPOINT, $reason, $actorValue, $head->chainSeq, $this->keys);

                return new AuditCheckpoint($written->chainSeq, $head->chainSeq, $head->hash, $pruned, $reason, $actorValue, $written->sealedAt ?? $this->store->now());
            });
        } finally {
            $lock->release();
        }
    }

    /**
     * Whether a sealed row is still in the action log, i.e. whether a delete could remove one (ZES-v-I2). Rows already
     * missing or pruned cannot be removed again, so a chain whose sealed rows are all gone needs no guard. The seal
     * lock is held, so no sealer adds a sealed row between this check and the delete.
     */
    private function hasLiveSealedRow(ActionLogTable $table): bool
    {
        $found = $table->connection->createQueryBuilder()
            ->select('1')
            ->from($this->store->schema()->sealTable())
            ->where("kind = 'row' AND EXISTS (SELECT 1 FROM " . $table->table . ' l WHERE l.' . $table->idColumn . ' = action_log_id)')
            ->setMaxResults(1)
            ->fetchOne();

        return $found !== false;
    }

    /**
     * Seal rows up to `$upTo` whose log row is gone and that no checkpoint names yet.
     *
     * @return list<int>
     */
    private function missingUnmarked(ActionLogTable $table, int $upTo): array
    {
        return array_map(intval(...), $table->connection->fetchFirstColumn(
            'SELECT chain_seq FROM ' . $this->store->schema()->sealTable() . ' WHERE ' . $this->missingCondition($table),
            [$upTo],
            [ParameterType::INTEGER],
        ));
    }

    /** Row entries up to the bound parameter whose log row is gone and that no checkpoint names. */
    private function missingCondition(ActionLogTable $table): string
    {
        return "kind = 'row' AND pruned_by IS NULL AND chain_seq <= ? AND NOT EXISTS (SELECT 1 FROM " . $table->table
            . ' l WHERE l.' . $table->idColumn . ' = action_log_id)';
    }

    /** After a long delete: a lock lost meanwhile means another writer may have sealed rows the delete removed. */
    private function ensureHeld(LockInterface $lock): void
    {
        if (!$lock->isAcquired() || $lock->isExpired()) {
            throw new SealLockedException(5, self::LOCK_LOST, true);
        }

        try {
            $lock->refresh();
        } catch (LockConflictedException $lost) {
            throw new SealLockedException(5, self::LOCK_LOST, true, $lost);
        }
    }
}

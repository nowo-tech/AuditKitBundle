<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Dbal;

use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use Nowo\AuditKitBundle\Seal\AuditCheckpoint;
use Nowo\AuditKitBundle\Seal\AuditCheckpointWriterInterface;

use function is_int;
use function mb_substr;
use function strlen;

/**
 * Since 2.3: DBAL checkpoint writer, under the seal lock. See docs/SEALING.md, "Checkpoints and pruning".
 *
 * @since 2.3.0
 */
final readonly class DbalAuditCheckpointWriter implements AuditCheckpointWriterInterface
{
    public function __construct(
        private SealStore $store,
        private SealLock $lock,
    ) {
    }

    public function checkpoint(string $reason, int|string|null $actor = null, ?callable $delete = null): ?AuditCheckpoint
    {
        if ($reason === '' || strlen($reason) > 64) {
            throw new InvalidArgumentException('The checkpoint reason must be 1 to 64 bytes long.');
        }

        $lock = $this->lock->acquire();
        try {
            $connection = $this->store->table()->connection;
            $head       = $this->store->head($connection);
            $createdAt  = $this->store->now();
            $actorValue = $actor === null ? null : mb_substr((string) $actor, 0, 191);
            $table      = $this->store->schema()->checkpointTable();

            $connection->insert($table, [
                'up_to_seq'  => $head->chainSeq,
                'head_hash'  => $head->hash,
                'row_count'  => $head->chainSeq,
                'reason'     => $reason,
                'actor'      => $actorValue,
                'created_at' => SealStore::timestampParameter($createdAt, $connection->getDatabasePlatform()),
            ]);
            $checkpoint = new AuditCheckpoint((int) $connection->lastInsertId(), $head->chainSeq, $head->hash, $head->chainSeq, $reason, $actorValue, $createdAt);

            if ($delete !== null) {
                $deleted = $delete($checkpoint);
                if (is_int($deleted) && $deleted === 0) {
                    // Nothing was pruned: the checkpoint would only hide history from verification.
                    $connection->delete($table, ['id' => $checkpoint->id], ['id' => ParameterType::INTEGER]);

                    return null;
                }
            }

            return $checkpoint;
        } finally {
            $lock->release();
        }
    }
}

<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Dbal;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Nowo\AuditKitBundle\Seal\AuditRedactorInterface;

use function array_chunk;
use function array_fill;
use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function implode;
use function intval;
use function is_int;

/**
 * Since 2.3: DBAL redactor, under the seal lock. See docs/SEALING.md, "Erasure (redaction)".
 *
 * @since 2.3.0
 */
final readonly class DbalAuditRedactor implements AuditRedactorInterface
{
    public const BATCH_SIZE = 500;

    public function __construct(
        private SealStore $store,
        private SealLock $lock,
    ) {
    }

    public function redact(array $actionLogIds): int
    {
        $ids = array_values(array_unique(array_map(intval(...), $actionLogIds)));
        if ($ids === []) {
            return 0;
        }

        $lock = $this->lock->acquire();
        try {
            $connection = $this->store->table()->connection;
            $sql        = 'UPDATE ' . $this->store->schema()->sealTable() . ' SET row_salt = NULL, redacted_at = ? WHERE redacted_at IS NULL AND action_log_id IN (?)';
            $now        = SealStore::timestampParameter($this->store->now(), $connection->getDatabasePlatform());
            $redacted   = 0;
            foreach (array_chunk($ids, self::BATCH_SIZE) as $chunk) {
                $redacted += (int) $connection->executeStatement($sql, [$now, $chunk], [ParameterType::STRING, ArrayParameterType::INTEGER]);
            }

            return $redacted;
        } finally {
            $lock->release();
        }
    }

    public function redactInvolving(int|string $userId): int
    {
        $table   = $this->store->table();
        $columns = array_values(array_filter([$table->actorColumn, $table->subjectColumn]));

        $lock = $this->lock->acquire();
        try {
            $connection = $table->connection;
            $type       = is_int($userId) ? ParameterType::INTEGER : ParameterType::STRING;
            $conditions = array_map(static fn (string $column): string => 'l.' . $column . ' = ?', $columns);

            return (int) $connection->executeStatement(
                'UPDATE ' . $this->store->schema()->sealTable() . ' SET row_salt = NULL, redacted_at = ? WHERE redacted_at IS NULL AND action_log_id IN ('
                . 'SELECT l.' . $table->idColumn . ' FROM ' . $table->table . ' l WHERE ' . ($conditions === [] ? '1 = 0' : implode(' OR ', $conditions)) . ')',
                [SealStore::timestampParameter($this->store->now(), $table->platform), ...array_fill(0, count($columns), $userId)],
                [ParameterType::STRING, ...array_fill(0, count($columns), $type)],
            );
        } finally {
            $lock->release();
        }
    }
}

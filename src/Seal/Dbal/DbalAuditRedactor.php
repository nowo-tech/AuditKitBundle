<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Dbal;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Nowo\AuditKitBundle\Seal\AuditRedactorInterface;
use Nowo\AuditKitBundle\Seal\AuditSealKeyProviderInterface;
use Nowo\AuditKitBundle\Seal\SealActivation;
use Nowo\AuditKitBundle\Seal\SealAlgorithm;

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
 * Since 2.3: DBAL redactor, under the seal lock. Each call that redacts rows appends one redaction entry to the chain
 * naming them (`redacted_by`). See docs/SEALING.md, "Erasure (redaction)".
 *
 * Since 2.4.0 the production guard ({@see SealActivation::assertSigned()}) runs only when a redaction entry would be
 * appended: a redaction that marks no sealed row never throws, and a refused one rolls its marks back.
 *
 * @since 2.3.0
 */
final readonly class DbalAuditRedactor implements AuditRedactorInterface
{
    public const BATCH_SIZE = 500;

    public const REASON = 'redact';

    public const REASON_INVOLVING = 'redact_involving';

    public function __construct(
        private SealStore $store,
        private SealLock $lock,
        private ?AuditSealKeyProviderInterface $keys = null,
        private ?SealActivation $activation = null,
    ) {
    }

    public function redact(array $actionLogIds): int
    {
        $ids = array_values(array_unique(array_map(intval(...), $actionLogIds)));
        if ($ids === []) {
            return 0;
        }

        return $this->redactWith(self::REASON, function (Connection $connection, int $entry, string $now) use ($ids): int {
            $sql      = 'UPDATE ' . $this->store->schema()->sealTable() . " SET row_salt = NULL, redacted_at = ?, redacted_by = ? WHERE kind = 'row' AND redacted_at IS NULL AND action_log_id IN (?)";
            $redacted = 0;
            foreach (array_chunk($ids, self::BATCH_SIZE) as $chunk) {
                $redacted += (int) $connection->executeStatement($sql, [$now, $entry, $chunk], [ParameterType::STRING, ParameterType::INTEGER, ArrayParameterType::INTEGER]);
            }

            return $redacted;
        });
    }

    public function redactInvolving(int|string $userId): int
    {
        $table      = $this->store->table();
        $columns    = array_values(array_filter([$table->actorColumn, $table->subjectColumn]));
        $type       = is_int($userId) ? ParameterType::INTEGER : ParameterType::STRING;
        $conditions = array_map(static fn (string $column): string => 'l.' . $column . ' = ?', $columns);

        return $this->redactWith(self::REASON_INVOLVING, fn (Connection $connection, int $entry, string $now): int => (int) $connection->executeStatement(
            'UPDATE ' . $this->store->schema()->sealTable() . " SET row_salt = NULL, redacted_at = ?, redacted_by = ? WHERE kind = 'row' AND redacted_at IS NULL AND action_log_id IN ("
            . 'SELECT l.' . $table->idColumn . ' FROM ' . $table->table . ' l WHERE ' . ($conditions === [] ? '1 = 0' : implode(' OR ', $conditions)) . ')',
            [$now, $entry, ...array_fill(0, count($columns), $userId)],
            [ParameterType::STRING, ParameterType::INTEGER, ...array_fill(0, count($columns), $type)],
        ));
    }

    /**
     * Marks rows with the next chain position and appends the redaction entry there, in one transaction under the lock.
     *
     * @param callable(Connection, int, string): int $mark
     */
    private function redactWith(string $reason, callable $mark): int
    {
        $lock = $this->lock->acquire();
        try {
            // @igor-ignore - transactional() only runs the closure; appendEntry() writes to the database, SealStore holds no state.
            return $this->store->table()->connection->transactional(function (Connection $connection) use ($reason, $mark): int {
                $head     = $this->store->head($connection);
                $redacted = $mark($connection, $head->chainSeq + 1, SealStore::timestampParameter($this->store->now(), $connection->getDatabasePlatform()));
                if ($redacted > 0) {
                    // Production guard, only when an entry is written; throwing here rolls the marks back.
                    $this->activation?->assertSigned();
                    // @igor-ignore - transactional() only runs the closure; appendEntry() writes to the database, SealStore holds no state.
                    $this->store->appendEntry($connection, $head, SealAlgorithm::KIND_REDACTION, $reason, null, null, $this->keys);
                }

                return $redacted;
            });
        } finally {
            $lock->release();
        }
    }
}

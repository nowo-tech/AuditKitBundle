<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Dbal;

use Doctrine\DBAL\ParameterType;
use Nowo\AuditKitBundle\Seal\AuditChainVerifierInterface;
use Nowo\AuditKitBundle\Seal\AuditCheckpoint;
use Nowo\AuditKitBundle\Seal\BreakReason;
use Nowo\AuditKitBundle\Seal\BrokenLink;
use Nowo\AuditKitBundle\Seal\CanonicalForm;
use Nowo\AuditKitBundle\Seal\Event\AuditChainBrokenEvent;
use Nowo\AuditKitBundle\Seal\Event\AuditChainVerifiedEvent;
use Nowo\AuditKitBundle\Seal\SealAlgorithm;
use Nowo\AuditKitBundle\Seal\VerificationResult;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;

use function hash_equals;
use function max;
use function min;

/**
 * Since 2.3: DBAL verifier. Walks the seal table in keyset batches joined to the log rows (constant memory). See
 * docs/SEALING.md, "Verification".
 *
 * @since 2.3.0
 */
final readonly class DbalAuditChainVerifier implements AuditChainVerifierInterface
{
    public function __construct(
        private SealStore $store,
        private int $batchSize = 1000,
        private ?EventDispatcherInterface $dispatcher = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function verify(?int $fromSeq = null, ?int $limit = null, ?callable $progress = null): VerificationResult
    {
        $startedAt  = $this->store->now();
        $table      = $this->store->table();
        $connection = $table->connection;
        $head       = $this->store->head($connection);
        $checkpoint = $this->store->latestCheckpoint($connection);
        $prunedUpTo = $checkpoint->upToSeq ?? 0;

        $from     = max(1, $fromSeq ?? $prunedUpTo + 1);
        $expected = $this->expectedPrevHash($table, $from, $checkpoint);
        $last     = $limit === null ? $head->chainSeq : min($head->chainSeq, $from + max(0, $limit) - 1);

        $sql = $table->platform->modifyLimitQuery(
            'SELECT s.chain_seq, s.action_log_id, s.prev_hash, s.row_hash, s.row_salt, s.pii_digest, s.redacted_at, ' . $table->selectList()
            . ' FROM ' . $this->store->schema()->sealTable() . ' s LEFT JOIN ' . $table->table . ' l ON l.' . $table->idColumn . ' = s.action_log_id'
            . ' WHERE s.chain_seq >= ? AND s.chain_seq <= ? ORDER BY s.chain_seq ASC',
            $this->batchSize,
        );

        $checked   = 0;
        $nextSeq   = $from;
        $broken    = null;
        $checkedTo = 0;
        while (!$broken instanceof BrokenLink && $nextSeq <= $last) {
            $rows = $connection->executeQuery($sql, [$nextSeq, $last], [ParameterType::INTEGER, ParameterType::INTEGER])->fetchAllAssociative();
            if ($rows === []) {
                $broken = new BrokenLink($nextSeq, null, BreakReason::SeqGap);

                break;
            }

            foreach ($rows as $row) {
                $broken = $this->check($table, $row, $nextSeq, $expected, $prunedUpTo);
                if ($broken instanceof BrokenLink) {
                    break;
                }

                $expected  = (string) $row['row_hash'];
                $checkedTo = $nextSeq;
                ++$nextSeq;
                ++$checked;
            }

            if ($progress !== null) {
                $progress($checkedTo, $head->chainSeq);
            }
        }

        $result = new VerificationResult(!$broken instanceof BrokenLink, $from, $checkedTo, $checked, $head->chainSeq, $head->hash, $broken, $startedAt, $this->store->now());
        $this->dispatcher?->dispatch(new AuditChainVerifiedEvent($result));
        if ($broken instanceof BrokenLink) {
            $this->logger?->error('audit.chain.broken', $broken->toArray());
            $this->dispatcher?->dispatch(new AuditChainBrokenEvent($result, $broken));
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function check(ActionLogTable $table, array $row, int $expectedSeq, string $expectedPrev, int $prunedUpTo): ?BrokenLink
    {
        $seq   = (int) $row['chain_seq'];
        $logId = (int) $row['action_log_id'];
        if ($seq !== $expectedSeq) {
            return new BrokenLink($expectedSeq, null, BreakReason::SeqGap);
        }

        if (!hash_equals($expectedPrev, (string) $row['prev_hash'])) {
            return new BrokenLink($seq, $logId, BreakReason::PrevHashMismatch);
        }

        if ($row[ActionLogTable::ID_ALIAS] === null) {
            return $seq <= $prunedUpTo ? null : new BrokenLink($seq, $logId, BreakReason::RowMissing);
        }

        [$plain, $personal] = $table->maps($row);
        $digest             = $row['pii_digest'] === null ? null : (string) $row['pii_digest'];
        if ($row['redacted_at'] === null && ($digest !== null || $row['row_salt'] !== null)) {
            $salt = $row['row_salt'] === null ? null : (string) $row['row_salt'];
            if ($salt === null || $digest === null || !hash_equals($digest, CanonicalForm::piiDigest($salt, $personal))) {
                return new BrokenLink($seq, $logId, BreakReason::PiiDigestMismatch);
            }
        }

        $hash = CanonicalForm::rowHash($expectedPrev, CanonicalForm::row($seq, $logId, $plain, $digest));

        return hash_equals((string) $row['row_hash'], $hash) ? null : new BrokenLink($seq, $logId, BreakReason::RowHashMismatch);
    }

    /** `prev_hash` the first checked row must have. */
    private function expectedPrevHash(ActionLogTable $table, int $from, ?AuditCheckpoint $checkpoint): string
    {
        if ($from === 1) {
            return SealAlgorithm::GENESIS_HASH;
        }

        if ($checkpoint instanceof AuditCheckpoint && $checkpoint->upToSeq === $from - 1) {
            return $checkpoint->headHash;
        }

        $previous = $table->connection->fetchOne(
            'SELECT row_hash FROM ' . $this->store->schema()->sealTable() . ' WHERE chain_seq = ?',
            [$from - 1],
            [ParameterType::INTEGER],
        );

        // A missing previous row cannot be told apart from tampering: the first row then fails on prev_hash.
        return $previous === false || $previous === null ? '' : (string) $previous;
    }
}

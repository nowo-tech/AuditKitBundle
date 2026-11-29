<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Dbal;

use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Nowo\AuditKitBundle\Seal\AuditChainVerifierInterface;
use Nowo\AuditKitBundle\Seal\AuditCheckpoint;
use Nowo\AuditKitBundle\Seal\AuditSealKeyProviderInterface;
use Nowo\AuditKitBundle\Seal\BreakReason;
use Nowo\AuditKitBundle\Seal\BrokenLink;
use Nowo\AuditKitBundle\Seal\CanonicalForm;
use Nowo\AuditKitBundle\Seal\ChainAnchor;
use Nowo\AuditKitBundle\Seal\ChainHead;
use Nowo\AuditKitBundle\Seal\Event\AuditChainBrokenEvent;
use Nowo\AuditKitBundle\Seal\Event\AuditChainVerifiedEvent;
use Nowo\AuditKitBundle\Seal\SealAlgorithm;
use Nowo\AuditKitBundle\Seal\VerificationResult;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;

use function base64_decode;
use function hash_equals;
use function implode;
use function in_array;
use function is_string;
use function max;
use function min;

/**
 * Since 2.3: DBAL verifier. Walks the seal table in keyset batches joined to the log rows (constant memory), then
 * looks for log rows that should have been sealed. See docs/SEALING.md, "Verification".
 *
 * @since 2.3.0
 */
final readonly class DbalAuditChainVerifier implements AuditChainVerifierInterface
{
    /** Default extra time after `settle_seconds` before an unsealed row counts as a break. */
    public const DEFAULT_UNSEALED_GRACE = 3600;

    /** Logged by every verification run without a signing key. */
    public const UNSIGNED_WARNING = 'audit.chain.unsigned: sealing.signing.algorithm is "none"; a database writer can forge a checkpoint or redaction entry that hides the deletion or redaction of any earlier row, and anchors do not notice. Configure a signing key.';

    public function __construct(
        private SealStore $store,
        private int $batchSize = 1000,
        private ?EventDispatcherInterface $dispatcher = null,
        private ?LoggerInterface $logger = null,
        private ?AuditSealKeyProviderInterface $keys = null,
        private int $settleSeconds = 2,
        private int $lookbackIds = 10000,
        private ?int $startAfterId = null,
        private int $unsealedGraceSeconds = self::DEFAULT_UNSEALED_GRACE,
    ) {
    }

    public function verify(?int $fromSeq = null, ?int $limit = null, ?callable $progress = null): VerificationResult
    {
        $startedAt = $this->store->now();
        if (!$this->keys instanceof AuditSealKeyProviderInterface) {
            $this->logger?->warning(self::UNSIGNED_WARNING);
        }

        $table      = $this->store->table();
        $connection = $table->connection;
        $head       = $this->store->head($connection);
        $checkpoint = $this->store->latestCheckpoint($connection);

        $from     = max(1, $fromSeq ?? ($checkpoint instanceof AuditCheckpoint ? $checkpoint->chainSeq : 1));
        $expected = $this->expectedPrevHash($table, $from);
        $last     = $limit === null ? $head->chainSeq : min($head->chainSeq, $from + max(0, $limit) - 1);

        $sql = $table->platform->modifyLimitQuery(
            'SELECT s.chain_seq, s.kind, s.action_log_id, s.prev_hash, s.row_hash, s.row_salt, s.pii_digest, s.redacted_at, s.redacted_by, s.pruned_by,'
            . ' s.sealed_at, s.entry_reason, s.entry_actor, s.entry_up_to, s.signature, p.kind AS pruned_kind, p.entry_up_to AS pruned_up_to,'
            . ' r.kind AS redacted_kind, ' . $table->selectList()
            . ' FROM ' . $this->store->schema()->sealTable() . ' s LEFT JOIN ' . $table->table . ' l ON l.' . $table->idColumn . ' = s.action_log_id'
            . ' LEFT JOIN ' . $this->store->schema()->sealTable() . ' p ON p.chain_seq = s.pruned_by'
            . ' LEFT JOIN ' . $this->store->schema()->sealTable() . ' r ON r.chain_seq = s.redacted_by'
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
                $broken = $this->check($table, $row, $nextSeq, $expected, $last);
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

        if (!$broken instanceof BrokenLink && $limit === null) {
            $broken = $this->firstUnsealedRow($table);
        }

        return $this->finish(new VerificationResult(!$broken instanceof BrokenLink, $from, $checkedTo, $checked, $head->chainSeq, $head->hash, $broken, $startedAt, $this->store->now()));
    }

    public function verifyAnchor(ChainAnchor $anchor): VerificationResult
    {
        $startedAt  = $this->store->now();
        $connection = $this->store->table()->connection;
        $head       = $this->store->head($connection);
        $reason     = $this->anchorBreak($anchor, $head);
        $broken     = $reason instanceof BreakReason ? new BrokenLink($anchor->headSeq, null, $reason) : null;

        return $this->finish(new VerificationResult(
            !$broken instanceof BrokenLink,
            $anchor->headSeq,
            $broken instanceof BrokenLink ? 0 : $anchor->headSeq,
            0,
            $head->chainSeq,
            $head->hash,
            $broken,
            $startedAt,
            $this->store->now(),
        ));
    }

    private function anchorBreak(ChainAnchor $anchor, ChainHead $head): ?BreakReason
    {
        if ($anchor->signature !== null || $this->keys instanceof AuditSealKeyProviderInterface) {
            $signature = $anchor->signature === null ? false : base64_decode($anchor->signature, true);
            if (!$this->keys instanceof AuditSealKeyProviderInterface || $signature === false || !$this->keys->verify($anchor->payload(), $signature)) {
                return BreakReason::AnchorSignature;
            }
        }

        if ($head->chainSeq < $anchor->headSeq) {
            return BreakReason::HeadRegressed;
        }

        $connection = $this->store->table()->connection;
        $hash       = $anchor->headSeq === 0 ? SealAlgorithm::GENESIS_HASH : $connection->fetchOne(
            'SELECT row_hash FROM ' . $this->store->schema()->sealTable() . ' WHERE chain_seq = ?',
            [$anchor->headSeq],
            [ParameterType::INTEGER],
        );
        $counts = $this->store->kindCounts($connection, $anchor->headSeq);

        if (!is_string($hash) || !hash_equals($hash, $anchor->headHash)
            || $counts !== ['row' => $anchor->rowCount, 'checkpoint' => $anchor->checkpointCount, 'redaction' => $anchor->redactionCount]) {
            return BreakReason::AnchorMismatch;
        }

        return null;
    }

    private function finish(VerificationResult $result): VerificationResult
    {
        $this->dispatcher?->dispatch(new AuditChainVerifiedEvent($result));
        if ($result->firstBroken instanceof BrokenLink) {
            $this->logger?->error('audit.chain.broken', $result->firstBroken->toArray());
            $this->dispatcher?->dispatch(new AuditChainBrokenEvent($result, $result->firstBroken));
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function check(ActionLogTable $table, array $row, int $expectedSeq, string $expectedPrev, int $lastSeq): ?BrokenLink
    {
        $seq   = (int) $row['chain_seq'];
        $logId = $row['action_log_id'] === null ? null : (int) $row['action_log_id'];
        if ($seq !== $expectedSeq) {
            return new BrokenLink($expectedSeq, null, BreakReason::SeqGap);
        }

        if (!hash_equals($expectedPrev, (string) $row['prev_hash'])) {
            return new BrokenLink($seq, $logId, BreakReason::PrevHashMismatch);
        }

        $kind = (string) $row['kind'];
        if ($kind !== SealAlgorithm::KIND_ROW) {
            return $this->checkEntry($table, $row, $seq, $kind, $expectedPrev);
        }

        if ($logId === null) {
            return new BrokenLink($seq, null, BreakReason::RowHashMismatch);
        }

        if ($row[ActionLogTable::ID_ALIAS] === null) {
            // Only a later checkpoint entry checked by this run, written on a head that included the row, may excuse a
            // missing row; that entry's signed digest covers every mark pointing to it.
            $excused = $this->markedBy($row['pruned_by'], $row['pruned_kind'], SealAlgorithm::KIND_CHECKPOINT, $seq, $lastSeq)
                && $row['pruned_up_to'] !== null && $seq <= (int) $row['pruned_up_to'];

            return $excused ? null : new BrokenLink($seq, $logId, BreakReason::RowMissing);
        }

        [$plain, $personal] = $table->maps($row);
        $digest             = $row['pii_digest'] === null ? null : (string) $row['pii_digest'];
        if ($row['redacted_at'] !== null) {
            if (!$this->markedBy($row['redacted_by'], $row['redacted_kind'], SealAlgorithm::KIND_REDACTION, $seq, $lastSeq) || $row['row_salt'] !== null) {
                return new BrokenLink($seq, $logId, BreakReason::RedactionUnrecorded);
            }
        } elseif ($digest !== null || $row['row_salt'] !== null) {
            $salt = $row['row_salt'] === null ? null : (string) $row['row_salt'];
            if ($salt === null || $digest === null || !hash_equals($digest, CanonicalForm::piiDigest($salt, $personal))) {
                return new BrokenLink($seq, $logId, BreakReason::PiiDigestMismatch);
            }
        }

        $hash = CanonicalForm::rowHash($expectedPrev, CanonicalForm::row($seq, $logId, $plain, $digest));

        return hash_equals((string) $row['row_hash'], $hash) ? null : new BrokenLink($seq, $logId, BreakReason::RowHashMismatch);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function checkEntry(ActionLogTable $table, array $row, int $seq, string $kind, string $prevHash): ?BrokenLink
    {
        if (!in_array($kind, [SealAlgorithm::KIND_CHECKPOINT, SealAlgorithm::KIND_REDACTION], true) || $row['action_log_id'] !== null) {
            return new BrokenLink($seq, null, BreakReason::RowHashMismatch);
        }

        $at        = SealStore::readTimestamp($row['sealed_at']) ?? new DateTimeImmutable('@0');
        $canonical = $this->store->entryCanonical(
            $table->connection,
            $seq,
            $kind,
            $at->format(SealStore::ENTRY_TIME_FORMAT),
            $row['entry_reason'] === null ? null : (string) $row['entry_reason'],
            $row['entry_actor'] === null ? null : (string) $row['entry_actor'],
            $row['entry_up_to'] === null ? null : (int) $row['entry_up_to'],
        );
        $hash = (string) $row['row_hash'];
        if (!hash_equals($hash, CanonicalForm::rowHash($prevHash, $canonical))) {
            return new BrokenLink($seq, null, BreakReason::RowHashMismatch);
        }

        if ($this->keys instanceof AuditSealKeyProviderInterface) {
            $signature = $row['signature'] === null ? false : base64_decode((string) $row['signature'], true);
            if ($signature === false || !$this->keys->verify($hash, $signature)) {
                return new BrokenLink($seq, null, BreakReason::EntrySignature);
            }
        }

        return null;
    }

    /**
     * A mark (`pruned_by` / `redacted_by`) pointing at an entry of the expected kind after the row and within the
     * range this run checks (so the entry's digest of its marks is verified too).
     */
    private function markedBy(mixed $mark, mixed $targetKind, string $kind, int $seq, int $lastSeq): bool
    {
        return $mark !== null && $targetKind === $kind && (int) $mark > $seq && (int) $mark <= $lastSeq;
    }

    /** The lowest log row that should have a seal row by now and has none. */
    private function firstUnsealedRow(ActionLogTable $table): ?BrokenLink
    {
        $connection = $table->connection;
        $highest    = $this->store->highestSealedLogId($connection);
        $late       = [];
        $params     = [];
        if ($highest !== null) {
            $late[]   = 'l.' . $table->idColumn . ' <= ?';
            $params[] = $highest - $this->lookbackIds;
        }

        if ($table->createdAtColumn !== null) {
            $now      = $this->store->clockNow();
            $format   = $table->platform->getDateTimeFormatString();
            $late[]   = 'l.' . $table->createdAtColumn . ' < ?';
            $params[] = $now->modify('-' . ($this->settleSeconds + $this->unsealedGraceSeconds) . ' seconds')->format($format);
            $late[]   = 'l.' . $table->createdAtColumn . ' > ?';
            $params[] = $now->modify('+' . $this->unsealedGraceSeconds . ' seconds')->format($format);
            $late[]   = 'l.' . $table->createdAtColumn . ' IS NULL';
        }

        if ($late === []) {
            return null; // @codeCoverageIgnore
        }

        $sql = 'SELECT MIN(l.' . $table->idColumn . ') FROM ' . $table->table . ' l LEFT JOIN ' . $this->store->schema()->sealTable()
            . ' s ON s.action_log_id = l.' . $table->idColumn . ' WHERE s.chain_seq IS NULL AND (' . implode(' OR ', $late) . ')';
        if ($this->startAfterId !== null) {
            $sql .= ' AND l.' . $table->idColumn . ' > ?';
            $params[] = $this->startAfterId;
        }

        $id = $connection->fetchOne($sql, $params);

        return $id === null || $id === false ? null : new BrokenLink(0, (int) $id, BreakReason::UnsealedRow);
    }

    /** `prev_hash` the first checked row must have. */
    private function expectedPrevHash(ActionLogTable $table, int $from): string
    {
        if ($from === 1) {
            return SealAlgorithm::GENESIS_HASH;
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

<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

/**
 * Since 2.3: recomputes the chain in keyset batches (constant memory) and stops at the first broken row.
 *
 * Without `$fromSeq` it starts after the latest checkpoint. Implementations dispatch
 * {@see Event\AuditChainVerifiedEvent} after every run and {@see Event\AuditChainBrokenEvent} when a row fails.
 *
 * @since 2.3.0
 */
interface AuditChainVerifierInterface
{
    /**
     * @param int|null $fromSeq first chain_seq to check (null: after the latest checkpoint)
     * @param int|null $limit maximum rows to check (null: up to the head)
     * @param (callable(int $checkedTo, int $headSeq): void)|null $progress called after each batch
     */
    public function verify(?int $fromSeq = null, ?int $limit = null, ?callable $progress = null): VerificationResult;

    /**
     * Checks an anchor (e.g. the copy stored outside the database) against the chain: its signature with the
     * configured key, a head at least as long as the anchor's, the `row_hash` at its `headSeq` and the entry counts up
     * to it. A failure names the anchor's `headSeq` with reason `anchor_signature`, `anchor_mismatch` or
     * `head_regressed`. Dispatches the same events as {@see self::verify()}.
     */
    public function verifyAnchor(ChainAnchor $anchor): VerificationResult;
}

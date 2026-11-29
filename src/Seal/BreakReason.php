<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

/**
 * Since 2.3: why verification stopped at a seal row.
 *
 * @since 2.3.0
 */
enum BreakReason: string
{
    /** The recomputed `row_hash` differs from the stored one (a sealed column was edited). */
    case RowHashMismatch = 'row_hash_mismatch';

    /** The row's `prev_hash` is not the previous row's `row_hash` (or the checkpoint head hash). */
    case PrevHashMismatch = 'prev_hash_mismatch';

    /** A non-redacted row's personal fields no longer give its stored `pii_digest`. */
    case PiiDigestMismatch = 'pii_digest_mismatch';

    /** The action log row of a seal row above the latest checkpoint is gone. */
    case RowMissing = 'row_missing';

    /** `chain_seq` is not the previous one plus 1 (seal rows deleted or inserted). */
    case SeqGap = 'seq_gap';
}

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

    /** The action log row of a seal row is gone and no checkpoint entry names it as pruned. */
    case RowMissing = 'row_missing';

    /** `redacted_at` is set on a row that no later redaction entry names (or its salt is still there). */
    case RedactionUnrecorded = 'redaction_unrecorded';

    /** A checkpoint / redaction entry has no valid signature of the configured key. */
    case EntrySignature = 'entry_signature';

    /** An action log row old enough to be sealed has no seal row (below the look-back window, or settled long ago). */
    case UnsealedRow = 'unsealed_row';

    /** Anchor check: the anchor's signature does not verify with the configured key. */
    case AnchorSignature = 'anchor_signature';

    /** Anchor check: the chain at the anchor's head has another hash or other entry counts. */
    case AnchorMismatch = 'anchor_mismatch';

    /** Anchor check: the chain is shorter than the anchor's head (its tail was removed). */
    case HeadRegressed = 'head_regressed';

    /** `chain_seq` is not the previous one plus 1 (seal rows deleted or inserted). */
    case SeqGap = 'seq_gap';
}

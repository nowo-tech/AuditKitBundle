<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

/**
 * Since 2.3: constants of the audit hash chain (see docs/SEALING.md for the canonical form).
 *
 * @since 2.3.0
 */
final class SealAlgorithm
{
    /** Version of the canonical form, stored in the `algo` column of every seal row. */
    public const V1 = 'v1';

    /** `prev_hash` of chain_seq 1: 64 zeros (lowercase hex SHA-256 width). */
    public const GENESIS_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    /** Bytes of random salt per row (`row_salt` stores them as 64 lowercase hex characters). */
    public const SALT_BYTES = 32;

    /** `kind` of an entry that seals one action log row. */
    public const KIND_ROW = 'row';

    /** `kind` of an entry written before rows are pruned; names the pruned rows (`pruned_by`). */
    public const KIND_CHECKPOINT = 'checkpoint';

    /** `kind` of an entry written by a redaction; names the redacted rows (`redacted_by`). */
    public const KIND_REDACTION = 'redaction';

    /** Log message written by the head anchor. */
    public const HEAD_LOG_MESSAGE = 'audit.chain.head';
}

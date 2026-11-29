<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

/**
 * Since 2.3: erasure support. Drops the `row_salt` of sealed rows and stamps `redacted_at`; verification then trusts
 * the stored `pii_digest` of those rows instead of recomputing it.
 *
 * Call it after (or in the same transaction as) rewriting the personal fields of the rows. Rows not sealed yet need
 * nothing: they are sealed with the values they have then. Both methods hold the seal lock (the sealer's), waiting up
 * to `sealing.lock_wait_seconds`, so a row cannot be sealed with its old values after it was redacted.
 *
 * @since 2.3.0
 */
interface AuditRedactorInterface
{
    /**
     * @param list<int> $actionLogIds
     *
     * @throws SealLockedException when the seal lock stays busy (CONFLICT_001, nothing written)
     *
     * @return int seal rows redacted now (already redacted rows are not counted)
     */
    public function redact(array $actionLogIds): int;

    /**
     * Redacts every sealed row whose actor or subject is this user id. Call it before deleting a user: the
     * `ON DELETE SET NULL` of actor_id / subject_id rewrites those rows.
     *
     * @throws SealLockedException when the seal lock stays busy (CONFLICT_001, nothing written)
     *
     * @return int seal rows redacted now
     */
    public function redactInvolving(int|string $userId): int;
}

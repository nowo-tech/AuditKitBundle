<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

/**
 * Since 2.3: appends a checkpoint entry to the chain around a delete of action log rows.
 *
 * Holds the seal lock while `$delete` runs and the entry is written, so no row is sealed in between. With `$delete`,
 * the entry names exactly the sealed rows whose log row the delete removed (their `pruned_by` is set to the entry);
 * rows that were already missing before stay unexcused, and verification reports them as `row_missing`. Without
 * `$delete` it names every sealed row whose log row is missing now: an explicit, recorded acknowledgement (actor and
 * reason are part of the entry). Call it from every code path that deletes action log rows (retention, clearing a
 * project's history, …). With sealing disabled the no-op implementation only runs `$delete`.
 *
 * @since 2.3.0
 */
interface AuditCheckpointWriterInterface
{
    /**
     * @param string $reason short machine-readable reason (e.g. "retention_purge"), at most 64 characters
     * @param int|string|null $actor who asked for it (stored as a string), null for scheduled jobs
     * @param (callable(callable(): void $keepAlive): mixed)|null $delete deletes the rows while the lock is held; call
     *                                                                    `$keepAlive` between batches of a long delete
     *                                                                    (it refreshes the lock)
     *
     * @throws SealLockedException when the seal lock stays busy (CONFLICT_001, nothing written), or expired while
     *                             `$delete` ran (CONFLICT_002: the rows are deleted but not named yet; run a
     *                             checkpoint without `$delete` to record them)
     *
     * @return AuditCheckpoint|null the checkpoint entry, null when `$delete` removed no sealed row or sealing is disabled
     */
    public function checkpoint(string $reason, int|string|null $actor = null, ?callable $delete = null): ?AuditCheckpoint;
}

<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

/**
 * Since 2.3: writes a checkpoint at the current chain head before rows are deleted.
 *
 * Holds the seal lock while it writes the checkpoint and runs `$delete`, so no row is sealed between the checkpoint and
 * the delete. Verification then accepts missing action log rows up to the checkpoint. Call it from every code path
 * that deletes action log rows (retention, clearing a project's history, …). With sealing disabled the no-op
 * implementation only runs `$delete`.
 *
 * @since 2.3.0
 */
interface AuditCheckpointWriterInterface
{
    /**
     * @param string $reason short machine-readable reason (e.g. "retention_purge"), at most 64 characters
     * @param int|string|null $actor who asked for it (stored as a string), null for scheduled jobs
     * @param (callable(AuditCheckpoint): (int|null))|null $delete deletes the rows while the lock is held and returns
     *                                                             how many it deleted; 0 removes the checkpoint again
     *
     * @throws SealLockedException when the seal lock stays busy longer than the configured wait
     *
     * @return AuditCheckpoint|null the checkpoint written, null when `$delete` returned 0 (nothing pruned) or sealing
     *                              is disabled
     */
    public function checkpoint(string $reason, int|string|null $actor = null, ?callable $delete = null): ?AuditCheckpoint;
}

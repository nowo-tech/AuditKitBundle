<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

/**
 * Since 2.3: writes a checkpoint at the current chain head before rows are deleted.
 *
 * Holds the seal lock while it writes the checkpoint and runs `$delete`, so no row is sealed between the checkpoint and
 * the delete. Verification then accepts missing action log rows up to the checkpoint. Call it from every code path
 * that deletes action log rows (retention, clearing a project's history, …).
 *
 * @since 2.3.0
 */
interface AuditCheckpointWriterInterface
{
    /**
     * @template T
     *
     * @param string $reason short machine-readable reason (e.g. "retention_purge"), at most 64 characters
     * @param int|string|null $actor who asked for it (stored as a string), null for scheduled jobs
     * @param (callable(AuditCheckpoint): T)|null $delete deletes the rows while the lock is held
     *
     * @throws SealLockedException when the seal lock stays busy longer than the configured wait
     *
     * @return AuditCheckpoint the checkpoint written
     */
    public function checkpoint(string $reason, int|string|null $actor = null, ?callable $delete = null): AuditCheckpoint;
}

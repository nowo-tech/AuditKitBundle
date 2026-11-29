<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

/**
 * Since 2.3: read side of the chain for an integrity page.
 *
 * @since 2.3.0
 */
interface AuditChainReaderInterface
{
    /** False when `sealing.enabled` is off, or (since 2.3.1) `sealing.active` is false now: the reader then answers an empty chain. */
    public function enabled(): bool;

    /** The last sealed row ({@see ChainHead::genesis()} when nothing is sealed). */
    public function head(): ChainHead;

    /** Action log rows without a seal row. */
    public function unsealedCount(): int;

    /** Seal state of one action log row: null when it is not sealed yet. */
    public function sealOf(int $actionLogId): ?SealRecord;

    public function latestCheckpoint(): ?AuditCheckpoint;

    /**
     * @return list<AuditCheckpoint> newest first
     */
    public function checkpoints(int $limit = 20): array;

    public function latestAnchor(): ?ChainAnchor;
}

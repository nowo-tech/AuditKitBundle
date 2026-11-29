<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

/**
 * Since 2.3: the daily head anchor. Stores it, logs `audit.chain.head`, signs it through the
 * {@see AuditSealKeyProviderInterface} port when one is configured and dispatches {@see Event\AuditChainAnchoredEvent}.
 * The bundle uploads nothing: the host stores the returned data where the database cannot rewrite it.
 *
 * @since 2.3.0
 */
interface AuditChainAnchorInterface
{
    /**
     * @param bool $force write a new anchor even when one exists for today (UTC)
     */
    public function anchor(bool $force = false): ChainAnchor;
}

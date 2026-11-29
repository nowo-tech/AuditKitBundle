<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

/**
 * Since 2.3: seals unsealed action log rows into the chain, in id order, under the seal lock.
 *
 * Never blocks: when another run holds the lock it returns at once with {@see SealRunResult::$locked} true. Writers of
 * the action log never wait for it.
 *
 * @since 2.3.0
 */
interface AuditSealerInterface
{
    /**
     * @param int|null $limit maximum rows to seal in this run (null: every settled unsealed row)
     */
    public function seal(?int $limit = null): SealRunResult;
}

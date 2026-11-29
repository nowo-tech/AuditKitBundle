<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Messenger;

/**
 * Since 2.3: asks a worker to run the sealer (e.g. from a Scheduler recurring message every minute).
 *
 * @since 2.3.0
 */
final readonly class SealAuditChainMessage
{
    public function __construct(public ?int $limit = null)
    {
    }
}

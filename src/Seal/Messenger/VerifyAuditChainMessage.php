<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Messenger;

/**
 * Since 2.3: asks a worker to verify the chain ("verify now", nightly run). The result arrives as
 * {@see \Nowo\AuditKitBundle\Seal\Event\AuditChainVerifiedEvent}.
 *
 * @since 2.3.0
 */
final readonly class VerifyAuditChainMessage
{
    public function __construct(public ?int $fromSeq = null, public ?int $limit = null)
    {
    }
}

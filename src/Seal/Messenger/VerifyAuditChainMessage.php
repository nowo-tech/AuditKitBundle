<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Messenger;

use Nowo\AuditKitBundle\Seal\Event\AuditChainVerifiedEvent;

/**
 * Since 2.3: asks a worker to verify the chain ("verify now", nightly run). The result arrives as
 * {@see AuditChainVerifiedEvent}.
 *
 * @since 2.3.0
 */
final readonly class VerifyAuditChainMessage
{
    public function __construct(public ?int $fromSeq = null, public ?int $limit = null)
    {
    }
}

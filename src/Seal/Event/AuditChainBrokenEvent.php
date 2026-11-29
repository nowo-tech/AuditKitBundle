<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Event;

use Nowo\AuditKitBundle\Seal\BrokenLink;
use Nowo\AuditKitBundle\Seal\VerificationResult;

/**
 * Since 2.3: dispatched when verification finds a broken row (alert administrators from a listener).
 *
 * @since 2.3.0
 */
final readonly class AuditChainBrokenEvent
{
    public function __construct(public VerificationResult $result, public BrokenLink $broken)
    {
    }
}

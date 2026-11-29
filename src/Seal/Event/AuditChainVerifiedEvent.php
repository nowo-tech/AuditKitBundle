<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Event;

use Nowo\AuditKitBundle\Seal\VerificationResult;

/**
 * Since 2.3: dispatched after every verification run (store the result to show it).
 *
 * @since 2.3.0
 */
final readonly class AuditChainVerifiedEvent
{
    public function __construct(public VerificationResult $result)
    {
    }
}

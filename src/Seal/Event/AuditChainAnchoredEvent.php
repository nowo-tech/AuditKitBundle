<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Event;

use Nowo\AuditKitBundle\Seal\ChainAnchor;

/**
 * Since 2.3: dispatched when a new head anchor is written (upload it from a listener).
 *
 * @since 2.3.0
 */
final readonly class AuditChainAnchoredEvent
{
    public function __construct(public ChainAnchor $anchor)
    {
    }
}

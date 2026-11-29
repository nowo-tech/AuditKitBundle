<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

/**
 * Since 2.3: the first seal row that failed verification.
 *
 * @since 2.3.0
 */
final readonly class BrokenLink
{
    public function __construct(
        public int $chainSeq,
        public ?int $actionLogId,
        public BreakReason $reason,
    ) {
    }

    /**
     * @return array{chainSeq: int, actionLogId: int|null, reason: string}
     */
    public function toArray(): array
    {
        return ['chainSeq' => $this->chainSeq, 'actionLogId' => $this->actionLogId, 'reason' => $this->reason->value];
    }
}

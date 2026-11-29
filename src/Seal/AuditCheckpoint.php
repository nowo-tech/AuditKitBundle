<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

use DateTimeImmutable;

/**
 * Since 2.3: a checkpoint entry of the chain (kind `checkpoint`, at `chainSeq`). It names exactly the rows pruned with
 * it (`prunedCount`, the seal rows whose `pruned_by` is `chainSeq`); `upToSeq` is the head it was written on and
 * `headHash` that head's hash.
 *
 * @since 2.3.0
 */
final readonly class AuditCheckpoint
{
    public function __construct(
        public int $chainSeq,
        public int $upToSeq,
        public string $headHash,
        public int $prunedCount,
        public string $reason,
        public ?string $actor,
        public DateTimeImmutable $createdAt,
    ) {
    }
}

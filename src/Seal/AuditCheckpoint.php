<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

use DateTimeImmutable;

/**
 * Since 2.3: a checkpoint row. Rows up to `upToSeq` may be pruned; verification starts after it with `headHash` as the
 * expected `prev_hash`.
 *
 * @since 2.3.0
 */
final readonly class AuditCheckpoint
{
    public function __construct(
        public int $id,
        public int $upToSeq,
        public string $headHash,
        public int $rowCount,
        public string $reason,
        public ?string $actor,
        public DateTimeImmutable $createdAt,
    ) {
    }
}

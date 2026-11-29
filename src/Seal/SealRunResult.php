<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

/**
 * Since 2.3: outcome of one sealing run.
 *
 * `locked` is true when another run held the seal lock: nothing was sealed and nothing waited.
 *
 * @since 2.3.0
 */
final readonly class SealRunResult
{
    public function __construct(
        public int $sealed,
        public int $headSeq,
        public string $headHash,
        public bool $locked = false,
    ) {
    }
}

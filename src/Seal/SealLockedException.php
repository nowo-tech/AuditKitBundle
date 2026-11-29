<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

use RuntimeException;
use Throwable;

/**
 * Since 2.3: the seal lock stayed busy, or another sealer committed the same chain position first (a sealer without a
 * shared lock store). Retry after {@see self::$retryAfterSeconds} (HTTP: 409 + Retry-After). {@see self::conflictCode()}
 * is CONFLICT_001 when nothing was written, CONFLICT_002 when earlier batches of the run stay committed.
 *
 * @since 2.3.0
 */
final class SealLockedException extends RuntimeException
{
    /** Nothing was written: safe to retry. */
    public const CODE = 'CONFLICT_001';

    /** Earlier batches of the run were committed and stay; the failed one was rolled back. */
    public const CODE_COMMITTED = 'CONFLICT_002';

    public function __construct(
        public readonly int $retryAfterSeconds = 5,
        string $message = 'The audit seal lock is busy: nothing was written, try again later.',
        public readonly bool $committed = false,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function conflictCode(): string
    {
        return $this->committed ? self::CODE_COMMITTED : self::CODE;
    }
}

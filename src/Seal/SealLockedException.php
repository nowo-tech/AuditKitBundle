<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

use RuntimeException;

/**
 * Since 2.3: the seal lock stayed busy (another sealer, checkpoint or concurrent writer of the chain). Nothing was
 * written: retry after {@see self::$retryAfterSeconds} (HTTP: 409 + Retry-After, code CONFLICT_001).
 *
 * @since 2.3.0
 */
final class SealLockedException extends RuntimeException
{
    public const CODE = 'CONFLICT_001';

    public function __construct(public readonly int $retryAfterSeconds = 5, string $message = 'The audit seal lock is busy: nothing was written, try again later.')
    {
        parent::__construct($message);
    }
}

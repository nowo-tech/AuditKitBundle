<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

use DateTimeImmutable;

/**
 * Since 2.3: one seal row as stored (the salt is never exposed).
 *
 * @since 2.3.0
 */
final readonly class SealRecord
{
    public function __construct(
        public int $chainSeq,
        public int $actionLogId,
        public string $prevHash,
        public string $rowHash,
        public ?string $piiDigest,
        public string $algo,
        public DateTimeImmutable $sealedAt,
        public ?DateTimeImmutable $redactedAt,
    ) {
    }
}

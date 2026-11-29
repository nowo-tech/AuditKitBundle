<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

use DateTimeImmutable;

/**
 * Since 2.3: the last sealed row of the chain. An empty chain has chainSeq 0, the genesis hash and no sealedAt.
 *
 * @since 2.3.0
 */
final readonly class ChainHead
{
    public function __construct(
        public int $chainSeq,
        public string $hash,
        public ?int $actionLogId,
        public ?DateTimeImmutable $sealedAt,
    ) {
    }

    public static function genesis(): self
    {
        return new self(0, SealAlgorithm::GENESIS_HASH, null, null);
    }
}

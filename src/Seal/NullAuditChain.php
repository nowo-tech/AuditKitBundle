<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

use DateTimeImmutable;

use function max;

/**
 * Since 2.3: what every chain port resolves to while `sealing.enabled` is off, so hosts inject the ports without
 * nullables. Nothing is sealed or stored: the chain is always empty, verification (also of an anchor) is an empty
 * successful run,
 * {@see self::checkpoint()} only runs the delete, redaction redacts nothing, and {@see self::enabled()} is false.
 *
 * @since 2.3.0
 */
final readonly class NullAuditChain implements AuditSealerInterface, AuditChainVerifierInterface, AuditCheckpointWriterInterface, AuditRedactorInterface, AuditChainReaderInterface, AuditChainAnchorInterface
{
    public function seal(?int $limit = null): SealRunResult
    {
        return new SealRunResult(0, 0, SealAlgorithm::GENESIS_HASH);
    }

    public function verify(?int $fromSeq = null, ?int $limit = null, ?callable $progress = null): VerificationResult
    {
        $now = new DateTimeImmutable();

        return new VerificationResult(true, max(1, $fromSeq ?? 1), 0, 0, 0, SealAlgorithm::GENESIS_HASH, null, $now, $now);
    }

    public function verifyAnchor(ChainAnchor $anchor): VerificationResult
    {
        $now = new DateTimeImmutable();

        return new VerificationResult(true, $anchor->headSeq, 0, 0, 0, SealAlgorithm::GENESIS_HASH, null, $now, $now);
    }

    public function checkpoint(string $reason, int|string|null $actor = null, ?callable $delete = null): ?AuditCheckpoint
    {
        if ($delete !== null) {
            $delete(static function (): void {
            });
        }

        return null;
    }

    public function redact(array $actionLogIds): int
    {
        return 0;
    }

    public function redactInvolving(int|string $userId): int
    {
        return 0;
    }

    public function enabled(): bool
    {
        return false;
    }

    public function head(): ChainHead
    {
        return ChainHead::genesis();
    }

    public function unsealedCount(): int
    {
        return 0;
    }

    public function sealOf(int $actionLogId): ?SealRecord
    {
        return null;
    }

    public function latestCheckpoint(): ?AuditCheckpoint
    {
        return null;
    }

    public function checkpoints(int $limit = 20): array
    {
        return [];
    }

    public function latestAnchor(): ?ChainAnchor
    {
        return null;
    }

    public function anchor(bool $force = false): ChainAnchor
    {
        return new ChainAnchor(SealAlgorithm::V1, 0, SealAlgorithm::GENESIS_HASH, 0, new DateTimeImmutable());
    }
}

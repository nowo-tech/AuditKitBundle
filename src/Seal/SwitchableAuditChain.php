<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

use Psr\Log\LoggerInterface;

/**
 * Since 2.4.0: what every chain port resolves to while `sealing.enabled` is on. It asks {@see SealActivation} on every
 * call whether the chain is active (`sealing.active`, env-capable) and delegates to the DBAL services, or answers like
 * {@see NullAuditChain} while it is inactive:
 *
 * - `seal()`, `verify()`, `verifyAnchor()`, `anchor()`: no-op (nothing sealed, an empty successful run, an unsigned
 *   genesis anchor that is not stored); the last three log the warning `audit.chain.inactive`;
 * - `checkpoint()`: only runs the host delete and writes no checkpoint entry (returns null);
 * - `redact()` / `redactInvolving()`: **always** delegate (erasure is a legal duty, and the salt of a sealed row must
 *   go): they mark the sealed rows and append their signed redaction entry, so verification still passes once the
 *   chain is active again. Rows not sealed yet need nothing, as when active;
 * - the reader answers an empty chain and `enabled()` is false.
 *
 * The production guard ({@see SealActivation::assertSigned()}) runs first on every active call that writes or verifies
 * chain entries. Redaction is guarded by the DBAL redactor itself, active or not, and only when it would append an
 * entry, so an erasure that writes nothing to the chain never throws. No state is kept here (FrankenPHP worker mode).
 *
 * @since 2.4.0
 */
final readonly class SwitchableAuditChain implements AuditSealerInterface, AuditChainVerifierInterface, AuditCheckpointWriterInterface, AuditRedactorInterface, AuditChainReaderInterface, AuditChainAnchorInterface
{
    public function __construct(
        private SealActivation $activation,
        private AuditSealerInterface $sealer,
        private AuditChainVerifierInterface $verifier,
        private AuditCheckpointWriterInterface $checkpoints,
        private AuditRedactorInterface $redactor,
        private AuditChainReaderInterface $reader,
        private AuditChainAnchorInterface $anchors,
        private ?LoggerInterface $logger = null,
        private NullAuditChain $inactive = new NullAuditChain(),
    ) {
    }

    public function seal(?int $limit = null): SealRunResult
    {
        return $this->ready() ? $this->sealer->seal($limit) : $this->inactive->seal($limit);
    }

    public function verify(?int $fromSeq = null, ?int $limit = null, ?callable $progress = null): VerificationResult
    {
        if ($this->ready()) {
            return $this->verifier->verify($fromSeq, $limit, $progress);
        }

        $this->logInactive('verify');

        return $this->inactive->verify($fromSeq, $limit, $progress);
    }

    public function verifyAnchor(ChainAnchor $anchor): VerificationResult
    {
        if ($this->ready()) {
            return $this->verifier->verifyAnchor($anchor);
        }

        $this->logInactive('verify_anchor');

        return $this->inactive->verifyAnchor($anchor);
    }

    public function checkpoint(string $reason, int|string|null $actor = null, ?callable $delete = null): ?AuditCheckpoint
    {
        return $this->ready()
            ? $this->checkpoints->checkpoint($reason, $actor, $delete)
            : $this->inactive->checkpoint($reason, $actor, $delete);
    }

    public function redact(array $actionLogIds): int
    {
        // The DBAL redactor runs the production guard itself, only when it would append a redaction entry.
        return $this->redactor->redact($actionLogIds);
    }

    public function redactInvolving(int|string $userId): int
    {
        return $this->redactor->redactInvolving($userId);
    }

    public function enabled(): bool
    {
        return $this->activation->active();
    }

    public function head(): ChainHead
    {
        return $this->activation->active() ? $this->reader->head() : $this->inactive->head();
    }

    public function unsealedCount(): int
    {
        return $this->activation->active() ? $this->reader->unsealedCount() : $this->inactive->unsealedCount();
    }

    public function sealOf(int $actionLogId): ?SealRecord
    {
        return $this->activation->active() ? $this->reader->sealOf($actionLogId) : $this->inactive->sealOf($actionLogId);
    }

    public function latestCheckpoint(): ?AuditCheckpoint
    {
        return $this->activation->active() ? $this->reader->latestCheckpoint() : $this->inactive->latestCheckpoint();
    }

    public function checkpoints(int $limit = 20): array
    {
        return $this->activation->active() ? $this->reader->checkpoints($limit) : $this->inactive->checkpoints($limit);
    }

    public function latestAnchor(): ?ChainAnchor
    {
        return $this->activation->active() ? $this->reader->latestAnchor() : $this->inactive->latestAnchor();
    }

    public function anchor(bool $force = false): ChainAnchor
    {
        if ($this->ready()) {
            return $this->anchors->anchor($force);
        }

        $this->logInactive('anchor');

        return $this->inactive->anchor($force);
    }

    /** ZES-AK-L1: an integrity check answered while inactive checked nothing; say so (no payload, no personal data). */
    private function logInactive(string $operation): void
    {
        $this->logger?->warning('audit.chain.inactive: sealing.active is false, nothing was verified or anchored.', ['operation' => $operation]);
    }

    /** True when the chain is active (after the production guard); false while it is switched off. */
    private function ready(): bool
    {
        if (!$this->activation->active()) {
            return false;
        }

        $this->activation->assertSigned();

        return true;
    }
}

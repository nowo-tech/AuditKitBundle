<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Messenger;

use Nowo\AuditKitBundle\Seal\AuditChainVerifierInterface;
use Nowo\AuditKitBundle\Seal\VerificationResult;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Since 2.3: handles {@see VerifyAuditChainMessage} (the verifier dispatches the result events).
 *
 * The extension registers it explicitly (tag `messenger.message_handler`) when symfony/messenger is installed; the
 * attribute documents the handled message. Retries and failures: see docs/SEALING.md, "Messenger".
 *
 * @since 2.3.0
 */
#[AsMessageHandler]
final readonly class VerifyAuditChainHandler
{
    public function __construct(private AuditChainVerifierInterface $verifier)
    {
    }

    public function __invoke(VerifyAuditChainMessage $message): VerificationResult
    {
        return $this->verifier->verify($message->fromSeq, $message->limit);
    }
}

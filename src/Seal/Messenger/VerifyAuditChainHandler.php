<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Messenger;

use Nowo\AuditKitBundle\Seal\AuditChainVerifierInterface;
use Nowo\AuditKitBundle\Seal\VerificationResult;

/**
 * Since 2.3: handles {@see VerifyAuditChainMessage} (the verifier dispatches the result events).
 *
 * @since 2.3.0
 */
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

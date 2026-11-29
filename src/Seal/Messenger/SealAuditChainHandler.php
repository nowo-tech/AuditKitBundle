<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Messenger;

use Nowo\AuditKitBundle\Seal\AuditSealerInterface;
use Nowo\AuditKitBundle\Seal\SealRunResult;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Since 2.3: handles {@see SealAuditChainMessage}.
 *
 * The extension registers it explicitly (tag `messenger.message_handler`) when symfony/messenger is installed; the
 * attribute documents the handled message. Retries and failures: see docs/SEALING.md, "Messenger".
 *
 * @since 2.3.0
 */
#[AsMessageHandler]
final readonly class SealAuditChainHandler
{
    public function __construct(private AuditSealerInterface $sealer)
    {
    }

    public function __invoke(SealAuditChainMessage $message): SealRunResult
    {
        return $this->sealer->seal($message->limit);
    }
}

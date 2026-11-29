<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Messenger;

use Nowo\AuditKitBundle\Seal\AuditSealerInterface;
use Nowo\AuditKitBundle\Seal\SealRunResult;

/**
 * Since 2.3: handles {@see SealAuditChainMessage}.
 *
 * @since 2.3.0
 */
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

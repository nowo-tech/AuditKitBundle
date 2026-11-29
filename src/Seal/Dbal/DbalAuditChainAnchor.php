<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Dbal;

use Nowo\AuditKitBundle\Seal\AuditChainAnchorInterface;
use Nowo\AuditKitBundle\Seal\AuditSealKeyProviderInterface;
use Nowo\AuditKitBundle\Seal\ChainAnchor;
use Nowo\AuditKitBundle\Seal\Event\AuditChainAnchoredEvent;
use Nowo\AuditKitBundle\Seal\SealAlgorithm;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;

use function base64_encode;

/**
 * Since 2.3: DBAL head anchor. See docs/SEALING.md, "Head anchors".
 *
 * @since 2.3.0
 */
final readonly class DbalAuditChainAnchor implements AuditChainAnchorInterface
{
    public function __construct(
        private SealStore $store,
        private ?AuditSealKeyProviderInterface $keys = null,
        private ?EventDispatcherInterface $dispatcher = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function anchor(bool $force = false): ChainAnchor
    {
        $connection = $this->store->table()->connection;
        $now        = $this->store->now();
        if (!$force) {
            // @igor-ignore - DateTimeImmutable::setTime() returns a new value; nothing shared is mutated.
            $today = $this->store->latestAnchor($connection, $now->setTime(0, 0));
            if ($today instanceof ChainAnchor) {
                return $today;
            }
        }

        $head      = $this->store->head($connection);
        $keyId     = $this->keys?->keyId();
        $payload   = ChainAnchor::payloadOf(SealAlgorithm::V1, $head->chainSeq, $head->hash, $head->chainSeq, $now, $keyId);
        $signature = $this->keys instanceof AuditSealKeyProviderInterface ? base64_encode($this->keys->sign($payload)) : null;
        $anchor    = new ChainAnchor(SealAlgorithm::V1, $head->chainSeq, $head->hash, $head->chainSeq, $now, $signature, $keyId, $this->keys?->algorithm());

        $connection->insert($this->store->schema()->anchorTable(), [
            'head_seq'            => $anchor->headSeq,
            'head_hash'           => $anchor->headHash,
            'row_count'           => $anchor->rowCount,
            'algo'                => $anchor->algo,
            'created_at'          => SealStore::timestampParameter($now, $connection->getDatabasePlatform()),
            'signature'           => $anchor->signature,
            'key_id'              => $anchor->keyId,
            'signature_algorithm' => $anchor->signatureAlgorithm,
        ]);

        $this->logger?->info(SealAlgorithm::HEAD_LOG_MESSAGE, ['head_seq' => $anchor->headSeq, 'head_hash' => $anchor->headHash, 'row_count' => $anchor->rowCount, 'key_id' => $keyId]);
        $this->dispatcher?->dispatch(new AuditChainAnchoredEvent($anchor));

        return $anchor;
    }
}

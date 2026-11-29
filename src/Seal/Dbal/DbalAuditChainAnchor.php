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

use function base64_decode;
use function base64_encode;

/**
 * Since 2.3: DBAL head anchor. Always describes the current head; a stored anchor of today is reused only when it is
 * not dated in the future, describes that same head and carries a valid signature. See docs/SEALING.md, "Head anchors".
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
        $head       = $this->store->head($connection);
        $counts     = $this->store->kindCounts($connection, $head->chainSeq);
        $keyId      = $this->keys?->keyId();
        $unsigned   = new ChainAnchor(SealAlgorithm::V1, $head->chainSeq, $head->hash, $counts['row'], $now, null, $keyId, $this->keys?->algorithm(), $counts['checkpoint'], $counts['redaction']);
        $anchor     = $this->keys instanceof AuditSealKeyProviderInterface
            ? new ChainAnchor($unsigned->algo, $unsigned->headSeq, $unsigned->headHash, $unsigned->rowCount, $now, base64_encode($this->keys->sign($unsigned->payload())), $keyId, $unsigned->signatureAlgorithm, $unsigned->checkpointCount, $unsigned->redactionCount)
            : $unsigned;

        if (!$force) {
            // @igor-ignore - DateTimeImmutable::setTime() returns a new value; nothing shared is mutated.
            $stored = $this->store->latestAnchor($connection, $now->setTime(0, 0), $now);
            if ($stored instanceof ChainAnchor && $this->sameHead($stored, $anchor)) {
                return $stored;
            }
        }

        $connection->insert($this->store->schema()->anchorTable(), [
            'head_seq'            => $anchor->headSeq,
            'head_hash'           => $anchor->headHash,
            'row_count'           => $anchor->rowCount,
            'checkpoint_count'    => $anchor->checkpointCount,
            'redaction_count'     => $anchor->redactionCount,
            'algo'                => $anchor->algo,
            'created_at'          => SealStore::timestampParameter($now, $connection->getDatabasePlatform()),
            'signature'           => $anchor->signature,
            'key_id'              => $anchor->keyId,
            'signature_algorithm' => $anchor->signatureAlgorithm,
        ]);

        $this->logger?->info(SealAlgorithm::HEAD_LOG_MESSAGE, [
            'head_seq'         => $anchor->headSeq,
            'head_hash'        => $anchor->headHash,
            'row_count'        => $anchor->rowCount,
            'checkpoint_count' => $anchor->checkpointCount,
            'redaction_count'  => $anchor->redactionCount,
            'key_id'           => $keyId,
        ]);
        $this->dispatcher?->dispatch(new AuditChainAnchoredEvent($anchor));

        return $anchor;
    }

    /** A stored anchor may stand for the fresh one only when it describes the same chain and its signature verifies. */
    private function sameHead(ChainAnchor $stored, ChainAnchor $fresh): bool
    {
        if ($stored->headSeq !== $fresh->headSeq || $stored->headHash !== $fresh->headHash || $stored->rowCount !== $fresh->rowCount
            || $stored->checkpointCount !== $fresh->checkpointCount || $stored->redactionCount !== $fresh->redactionCount
            || $stored->algo !== $fresh->algo || $stored->keyId !== $fresh->keyId) {
            return false;
        }

        if (!$this->keys instanceof AuditSealKeyProviderInterface) {
            return $stored->signature === null;
        }

        $signature = $stored->signature === null ? false : base64_decode($stored->signature, true);

        return $signature !== false && $this->keys->verify($stored->payload(), $signature);
    }
}

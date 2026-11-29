<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

use DateTimeImmutable;
use DateTimeInterface;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * Since 2.3: a head anchor, handed to the host as data (store it outside the database, e.g. next to the backups).
 *
 * The signature covers {@see self::payload()}: the canonical JSON of algo, headSeq, headHash, rowCount, createdAt and
 * keyId. `signature` is base64 (null when no key port is configured).
 *
 * @since 2.3.0
 */
final readonly class ChainAnchor
{
    public function __construct(
        public string $algo,
        public int $headSeq,
        public string $headHash,
        public int $rowCount,
        public DateTimeImmutable $createdAt,
        public ?string $signature = null,
        public ?string $keyId = null,
        public ?string $signatureAlgorithm = null,
    ) {
    }

    /** The exact bytes that are signed. */
    public function payload(): string
    {
        return self::payloadOf($this->algo, $this->headSeq, $this->headHash, $this->rowCount, $this->createdAt, $this->keyId);
    }

    public static function payloadOf(string $algo, int $headSeq, string $headHash, int $rowCount, DateTimeImmutable $createdAt, ?string $keyId): string
    {
        return json_encode([
            'algo'      => $algo,
            'createdAt' => $createdAt->format(DateTimeInterface::ATOM),
            'headHash'  => $headHash,
            'headSeq'   => $headSeq,
            'keyId'     => $keyId,
            'rowCount'  => $rowCount,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * @return array{algo: string, headSeq: int, headHash: string, rowCount: int, createdAt: string, signature: string|null, keyId: string|null, signatureAlgorithm: string|null}
     */
    public function toArray(): array
    {
        return [
            'algo'               => $this->algo,
            'headSeq'            => $this->headSeq,
            'headHash'           => $this->headHash,
            'rowCount'           => $this->rowCount,
            'createdAt'          => $this->createdAt->format(DateTimeInterface::ATOM),
            'signature'          => $this->signature,
            'keyId'              => $this->keyId,
            'signatureAlgorithm' => $this->signatureAlgorithm,
        ];
    }
}

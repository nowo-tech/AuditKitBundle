<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

use function is_int;
use function is_string;
use function sprintf;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * Since 2.3: a head anchor, handed to the host as data (store it outside the database, e.g. next to the backups) and
 * checked later with {@see AuditChainVerifierInterface::verifyAnchor()}.
 *
 * `rowCount`, `checkpointCount` and `redactionCount` are the chain entries of each kind up to `headSeq`. The signature
 * covers {@see self::payload()}: the canonical JSON of algo, checkpointCount, createdAt, headHash, headSeq, keyId,
 * redactionCount and rowCount. `signature` is base64 (null when no key port is configured).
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
        public int $checkpointCount = 0,
        public int $redactionCount = 0,
    ) {
    }

    /** The exact bytes that are signed. */
    public function payload(): string
    {
        return json_encode([
            'algo'            => $this->algo,
            'checkpointCount' => $this->checkpointCount,
            'createdAt'       => $this->createdAt->format(DateTimeInterface::ATOM),
            'headHash'        => $this->headHash,
            'headSeq'         => $this->headSeq,
            'keyId'           => $this->keyId,
            'redactionCount'  => $this->redactionCount,
            'rowCount'        => $this->rowCount,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * @return array{algo: string, headSeq: int, headHash: string, rowCount: int, checkpointCount: int, redactionCount: int, createdAt: string, signature: string|null, keyId: string|null, signatureAlgorithm: string|null}
     */
    public function toArray(): array
    {
        return [
            'algo'               => $this->algo,
            'headSeq'            => $this->headSeq,
            'headHash'           => $this->headHash,
            'rowCount'           => $this->rowCount,
            'checkpointCount'    => $this->checkpointCount,
            'redactionCount'     => $this->redactionCount,
            'createdAt'          => $this->createdAt->format(DateTimeInterface::ATOM),
            'signature'          => $this->signature,
            'keyId'              => $this->keyId,
            'signatureAlgorithm' => $this->signatureAlgorithm,
        ];
    }

    /**
     * The anchor of a {@see self::toArray()} copy (e.g. the JSON file stored outside the database).
     *
     * @param array<mixed> $data
     *
     * @throws InvalidArgumentException when a field is missing or has the wrong type
     */
    public static function fromArray(array $data): self
    {
        foreach (['algo', 'headHash', 'createdAt'] as $key) {
            if (!is_string($data[$key] ?? null)) {
                throw new InvalidArgumentException(sprintf('The anchor field "%s" must be a string.', $key));
            }
        }

        foreach (['headSeq', 'rowCount', 'checkpointCount', 'redactionCount'] as $key) {
            if (!is_int($data[$key] ?? null)) {
                throw new InvalidArgumentException(sprintf('The anchor field "%s" must be an integer.', $key));
            }
        }

        foreach (['signature', 'keyId', 'signatureAlgorithm'] as $key) {
            if (($data[$key] ?? null) !== null && !is_string($data[$key])) {
                throw new InvalidArgumentException(sprintf('The anchor field "%s" must be a string or null.', $key));
            }
        }

        return new self(
            $data['algo'],
            $data['headSeq'],
            $data['headHash'],
            $data['rowCount'],
            (new DateTimeImmutable($data['createdAt']))->setTimezone(new DateTimeZone('UTC')),
            $data['signature'] ?? null,
            $data['keyId'] ?? null,
            $data['signatureAlgorithm'] ?? null,
            $data['checkpointCount'],
            $data['redactionCount'],
        );
    }
}

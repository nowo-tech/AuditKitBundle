<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Signing;

use InvalidArgumentException;
use Nowo\AuditKitBundle\Seal\AuditSealKeyProviderInterface;
use SensitiveParameter;

use function hash_equals;
use function hash_hmac;
use function strlen;

/**
 * Since 2.3: HMAC-SHA-256 anchor signatures with a shared secret (at least 32 bytes).
 *
 * @since 2.3.0
 */
final readonly class HmacSealKeyProvider implements AuditSealKeyProviderInterface
{
    public const ALGORITHM = 'hmac-sha256';

    public const MIN_SECRET_BYTES = 32;

    public function __construct(
        #[SensitiveParameter]
        private string $secret,
        private string $keyId = 'default',
    ) {
        if (strlen($secret) < self::MIN_SECRET_BYTES) {
            throw new InvalidArgumentException('The HMAC seal key must be at least 32 bytes long.');
        }
    }

    public function keyId(): string
    {
        return $this->keyId;
    }

    public function algorithm(): string
    {
        return self::ALGORITHM;
    }

    public function sign(string $payload): string
    {
        return hash_hmac('sha256', $payload, $this->secret, true);
    }

    public function verify(string $payload, string $signature): bool
    {
        return hash_equals($this->sign($payload), $signature);
    }

    /**
     * @return array{keyId: string, secret: string}
     */
    public function __debugInfo(): array
    {
        return ['keyId' => $this->keyId, 'secret' => '[redacted]'];
    }
}

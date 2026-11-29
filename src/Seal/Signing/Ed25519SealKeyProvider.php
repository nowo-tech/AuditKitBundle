<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Signing;

use InvalidArgumentException;
use Nowo\AuditKitBundle\Seal\AuditSealKeyProviderInterface;
use SensitiveParameter;

use function base64_decode;
use function function_exists;
use function hash_equals;
use function sodium_crypto_sign_detached;
use function sodium_crypto_sign_publickey_from_secretkey;
use function sodium_crypto_sign_secretkey;
use function sodium_crypto_sign_seed_keypair;
use function sodium_crypto_sign_verify_detached;
use function strlen;
use function substr;

use const SODIUM_CRYPTO_SIGN_BYTES;
use const SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES;
use const SODIUM_CRYPTO_SIGN_SECRETKEYBYTES;
use const SODIUM_CRYPTO_SIGN_SEEDBYTES;

/**
 * Since 2.3: Ed25519 anchor signatures (ext-sodium). Anyone with {@see self::publicKey()} can check an anchor with
 * {@see self::verifyWithPublicKey()}, without the secret key.
 *
 * The key is base64 of the 64-byte secret key of `sodium_crypto_sign_keypair()` (or of a 32-byte seed).
 *
 * @since 2.3.0
 */
final readonly class Ed25519SealKeyProvider implements AuditSealKeyProviderInterface
{
    public const ALGORITHM = 'ed25519';

    private string $secretKey;

    public function __construct(
        #[SensitiveParameter]
        string $base64SecretKey,
        private string $keyId = 'default',
    ) {
        if (!function_exists('sodium_crypto_sign_detached')) {
            throw new InvalidArgumentException('Ed25519 seal signatures need the sodium PHP extension.'); // @codeCoverageIgnore
        }

        $raw = base64_decode($base64SecretKey, true);
        if ($raw !== false && strlen($raw) === SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            $raw = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($raw));
        }

        if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new InvalidArgumentException('The Ed25519 seal key must be base64 of a 64-byte secret key or a 32-byte seed.');
        }

        // The second half of a secret key is its public key: it must be the one its seed (first half) derives.
        if (!hash_equals(sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(substr($raw, 0, SODIUM_CRYPTO_SIGN_SEEDBYTES))), $raw)) {
            throw new InvalidArgumentException('The Ed25519 seal key is not a valid key pair: its public half does not match its seed.');
        }

        $this->secretKey = $raw;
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
        return sodium_crypto_sign_detached($payload, $this->secretKey);
    }

    public function verify(string $payload, string $signature): bool
    {
        return self::verifyWithPublicKey($payload, $signature, $this->publicKey());
    }

    /**
     * @return array{keyId: string, secretKey: string}
     */
    public function __debugInfo(): array
    {
        return ['keyId' => $this->keyId, 'secretKey' => '[redacted]'];
    }

    /** Raw 32-byte public key (publish its base64 for auditors). */
    public function publicKey(): string
    {
        return sodium_crypto_sign_publickey_from_secretkey($this->secretKey);
    }

    public static function verifyWithPublicKey(string $payload, string $signature, string $publicKey): bool
    {
        if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return false;
        }

        return sodium_crypto_sign_verify_detached($signature, $payload, $publicKey);
    }
}

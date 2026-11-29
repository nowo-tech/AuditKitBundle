<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

/**
 * Since 2.3: host port that signs head anchors and checkpoint / redaction entries. The bundle ships {@see Signing\HmacSealKeyProvider} (shared secret)
 * and {@see Signing\Ed25519SealKeyProvider} (ext-sodium; an outside auditor checks anchors with the public key).
 *
 * @since 2.3.0
 */
interface AuditSealKeyProviderInterface
{
    /** Stable identifier of the key (rotations get a new id). */
    public function keyId(): string;

    /** "hmac-sha256" or "ed25519" (or a host value). */
    public function algorithm(): string;

    /** Raw signature bytes of `$payload` (the anchor base64-encodes them). */
    public function sign(string $payload): string;

    /** Whether `$signature` (raw bytes) is this key's signature of `$payload`. */
    public function verify(string $payload, string $signature): bool;
}

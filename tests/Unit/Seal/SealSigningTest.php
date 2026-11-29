<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Tests\Unit\Seal;

use InvalidArgumentException;
use Nowo\AuditKitBundle\Seal\Signing\Ed25519SealKeyProvider;
use Nowo\AuditKitBundle\Seal\Signing\HmacSealKeyProvider;
use PHPUnit\Framework\TestCase;

use const SODIUM_CRYPTO_SIGN_SEEDBYTES;

final class SealSigningTest extends TestCase
{
    public function testHmac(): void
    {
        $provider = new HmacSealKeyProvider(str_repeat('s', 32), 'k1');

        self::assertSame('k1', $provider->keyId());
        self::assertSame('hmac-sha256', $provider->algorithm());
        self::assertTrue($provider->verify('payload', $provider->sign('payload')));
        self::assertFalse($provider->verify('other', $provider->sign('payload')));
    }

    public function testHmacNeedsALongSecret(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HmacSealKeyProvider('short');
    }

    public function testEd25519FromSecretKeyAndSeed(): void
    {
        $seed     = str_repeat("\x01", SODIUM_CRYPTO_SIGN_SEEDBYTES);
        $fromSeed = new Ed25519SealKeyProvider(base64_encode($seed), 'k2');
        $fromKey  = new Ed25519SealKeyProvider(base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($seed))));

        self::assertSame('k2', $fromSeed->keyId());
        self::assertSame('default', $fromKey->keyId());
        self::assertSame('ed25519', $fromSeed->algorithm());
        self::assertSame($fromSeed->publicKey(), $fromKey->publicKey());

        $signature = $fromSeed->sign('payload');
        self::assertTrue(Ed25519SealKeyProvider::verifyWithPublicKey('payload', $signature, $fromKey->publicKey()));
        self::assertFalse(Ed25519SealKeyProvider::verifyWithPublicKey('other', $signature, $fromKey->publicKey()));
        self::assertFalse(Ed25519SealKeyProvider::verifyWithPublicKey('payload', 'short', $fromKey->publicKey()));
        self::assertFalse(Ed25519SealKeyProvider::verifyWithPublicKey('payload', $signature, 'short'));
    }

    public function testEd25519RejectsBadKeys(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Ed25519SealKeyProvider('not base64!');
    }

    public function testEd25519RejectsAWrongLength(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Ed25519SealKeyProvider(base64_encode('abc'));
    }
}

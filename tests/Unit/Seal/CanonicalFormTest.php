<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Tests\Unit\Seal;

use InvalidArgumentException;
use Nowo\AuditKitBundle\Seal\CanonicalForm;
use Nowo\AuditKitBundle\Seal\SealAlgorithm;
use PHPUnit\Framework\TestCase;

/** Canonical form v1: frozen test vectors (a change here is a new algorithm version). */
final class CanonicalFormTest extends TestCase
{
    public function testEncodesSortedLengthPrefixedEntriesWithoutNulls(): void
    {
        self::assertSame('6:action5:login', CanonicalForm::encodeMap(['scope' => null, 'action' => 'login']));
        self::assertSame('1:a0:1:b3:éx', CanonicalForm::encodeMap(['b' => 'éx', 'a' => '']));
        self::assertSame('', CanonicalForm::encodeMap([]));
    }

    public function testRowAddsTheChainEntries(): void
    {
        self::assertSame(
            '5:@algo2:v13:@id2:424:@pii3:abc4:@seq1:76:action5:login',
            CanonicalForm::row(7, 42, ['action' => 'login'], 'abc'),
        );
        self::assertSame('5:@algo2:v13:@id1:14:@seq1:1', CanonicalForm::row(1, 1, [], null));
    }

    public function testRowHashAndDigestVectors(): void
    {
        $canonical = CanonicalForm::row(1, 1, ['action' => 'login'], null);
        self::assertSame(hash('sha256', SealAlgorithm::GENESIS_HASH . $canonical), CanonicalForm::rowHash(SealAlgorithm::GENESIS_HASH, $canonical));
        self::assertSame(
            'a1bdbcdfd6815b51b2babda17b650e8ca2ae7fe6c11972df52dab38cd6f84eb4',
            CanonicalForm::rowHash(SealAlgorithm::GENESIS_HASH, '6:action5:login'),
        );

        $salt = str_repeat('ab', 32);
        self::assertSame(
            hash_hmac('sha256', '9:ipAddress8:10.0.0.1', (string) hex2bin($salt)),
            CanonicalForm::piiDigest($salt, ['ipAddress' => '10.0.0.1', 'context' => null]),
        );
    }

    public function testRejectsAMalformedSalt(): void
    {
        $this->expectException(InvalidArgumentException::class);
        CanonicalForm::piiDigest(str_repeat('zz', 32), []);
    }

    public function testRejectsAShortSalt(): void
    {
        $this->expectException(InvalidArgumentException::class);
        CanonicalForm::piiDigest('ab', []);
    }

    public function testCanonicalJsonAndKeys(): void
    {
        self::assertSame('{"a":{"x":1.0,"y":"é/"},"b":[3,1]}', CanonicalForm::json(['b' => [3, 1], 'a' => ['y' => 'é/', 'x' => 1.0]]));
        self::assertSame('"s"', CanonicalForm::json('s'));
        self::assertSame('["a","b"]', CanonicalForm::keys(['b' => 1, 'a' => 2]));
        self::assertNull(CanonicalForm::keys([1, 2]));
        self::assertNull(CanonicalForm::keys([]));
        self::assertNull(CanonicalForm::keys('x'));
    }

    public function testEntryAndSetDigest(): void
    {
        self::assertSame(
            '5:@algo2:v13:@at19:2026-01-01 00:00:005:@kind10:checkpoint4:@seq1:46:@up_to1:3',
            CanonicalForm::entry(4, 'checkpoint', ['at' => '2026-01-01 00:00:00', 'reason' => null, 'up_to' => 3]),
        );
        self::assertSame(hash('sha256', "1\n3\n"), CanonicalForm::setDigest([1, 3]));
        self::assertSame(hash('sha256', ''), CanonicalForm::setDigest([]));
    }

    public function testNumbersThatDoNotSurviveARoundTripAreTagged(): void
    {
        self::assertSame(
            '{"a":{"$n":"12345678901234567890"},"b":1.5,"c":"x 1.50\\" 9","d":{"$n":"0.10000000000000001"},"e":-3,"f":{"$n":"1.50"},"g":{"$n":"1e2"},"h":[1.0],"i":{"$n":"-0"}}',
            CanonicalForm::tagNumbers('{"a":12345678901234567890,"b":1.5,"c":"x 1.50\\" 9","d":0.10000000000000001,"e":-3,"f":1.50,"g":1e2,"h":[1.0],"i":-0}'),
        );
    }

    public function testKeysThatLookLikeTheNumberTagAreEscaped(): void
    {
        self::assertSame('{"$$n":"12345678901234567890","$$$n":1,"x":"$n"}', CanonicalForm::tagNumbers('{"$n":"12345678901234567890","$$n":1,"x":"$n"}'));
        self::assertSame('{"$$n" : 1}', CanonicalForm::tagNumbers('{"\\u0024n" : 1}'));
        self::assertNotSame(
            CanonicalForm::json(json_decode(CanonicalForm::tagNumbers('{"a":{"$n":"12345678901234567890"}}'), true)),
            CanonicalForm::json(json_decode(CanonicalForm::tagNumbers('{"a":12345678901234567890}'), true)),
        );
    }
}

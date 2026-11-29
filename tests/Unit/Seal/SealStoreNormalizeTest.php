<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Tests\Unit\Seal;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use InvalidArgumentException;
use Nowo\AuditKitBundle\Seal\Dbal\SealStore;
use Nowo\AuditKitBundle\Seal\SealSchema;
use PHPUnit\Framework\TestCase;
use stdClass;

use const DATE_ATOM;

final class SealStoreNormalizeTest extends TestCase
{
    public function testNormalisesByDoctrineType(): void
    {
        $platform = new SQLitePlatform();

        self::assertNull(SealStore::normalize(null, null, $platform));
        self::assertSame('42', SealStore::normalize(42, Type::getType(Types::INTEGER), $platform));
        self::assertSame('1', SealStore::normalize('1', Type::getType(Types::BOOLEAN), $platform));
        self::assertSame('0', SealStore::normalize(false, null, $platform));
        self::assertSame('2026-11-29 10:00:00.000000', SealStore::normalize('2026-11-29 10:00:00', Type::getType(Types::DATETIME_IMMUTABLE), $platform));
        self::assertSame('2026-11-29 00:00:00.000000', SealStore::normalize('2026-11-29', Type::getType(Types::DATE_MUTABLE), $platform));
        self::assertSame('+P01Y00M00DT00H00M00S', SealStore::normalize('+P01Y00M00DT00H00M00S', Type::getType(Types::DATEINTERVAL), $platform));
        self::assertSame('{"a":1,"b":2}', SealStore::normalize('{"b":2,"a":1}', Type::getType(Types::JSON), $platform));
        self::assertSame('{oops', SealStore::normalize('{oops', Type::getType(Types::JSON), $platform));
        self::assertSame('[1]', SealStore::normalize([1], Type::getType(Types::JSON), $platform));
        self::assertNotSame(
            SealStore::normalize('{"n":12345678901234567890}', Type::getType(Types::JSON), $platform),
            SealStore::normalize('{"n":12345678901234567891}', Type::getType(Types::JSON), $platform),
        );

        $stream = fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        fwrite($stream, 'blob');
        rewind($stream);
        self::assertSame('blob', SealStore::normalize($stream, null, $platform));
    }

    public function testNormalisesKeys(): void
    {
        self::assertNull(SealStore::normalizeKeys(null));
        self::assertNull(SealStore::normalizeKeys('{oops'));
        self::assertSame('["a","b"]', SealStore::normalizeKeys('{"b":1,"a":2}'));

        $stream = fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        fwrite($stream, '{"k":1}');
        rewind($stream);
        self::assertSame('["k"]', SealStore::normalizeKeys($stream));
    }

    public function testReadsTimestampsAsUtc(): void
    {
        self::assertNull(SealStore::readTimestamp(null));
        self::assertNull(SealStore::readTimestamp(''));
        self::assertSame('2026-11-29T10:00:00+00:00', SealStore::readTimestamp('2026-11-29 10:00:00.123456')?->format(DATE_ATOM));
    }

    public function testNeedsAnEntityManagerForTheLog(): void
    {
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn(null);

        $this->expectException(InvalidArgumentException::class);
        (new SealStore($registry, stdClass::class, new SealSchema()))->table();
    }
}

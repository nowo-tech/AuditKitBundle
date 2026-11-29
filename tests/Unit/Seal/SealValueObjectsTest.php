<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Tests\Unit\Seal;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\AuditKitBundle\Seal\AuditCheckpoint;
use Nowo\AuditKitBundle\Seal\BreakReason;
use Nowo\AuditKitBundle\Seal\BrokenLink;
use Nowo\AuditKitBundle\Seal\ChainAnchor;
use Nowo\AuditKitBundle\Seal\ChainHead;
use Nowo\AuditKitBundle\Seal\Event\AuditChainAnchoredEvent;
use Nowo\AuditKitBundle\Seal\Event\AuditChainBrokenEvent;
use Nowo\AuditKitBundle\Seal\Event\AuditChainVerifiedEvent;
use Nowo\AuditKitBundle\Seal\Messenger\SealAuditChainMessage;
use Nowo\AuditKitBundle\Seal\Messenger\VerifyAuditChainMessage;
use Nowo\AuditKitBundle\Seal\SealAlgorithm;
use Nowo\AuditKitBundle\Seal\SealFieldMap;
use Nowo\AuditKitBundle\Seal\SealLockedException;
use Nowo\AuditKitBundle\Seal\SealRecord;
use Nowo\AuditKitBundle\Seal\VerificationResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SealValueObjectsTest extends TestCase
{
    public function testVerificationResultToArray(): void
    {
        $at     = new DateTimeImmutable('2026-11-29T10:00:00+00:00');
        $broken = new BrokenLink(7, 70, BreakReason::RowMissing);
        $result = new VerificationResult(false, 1, 6, 6, 9, 'h', $broken, $at, $at);

        self::assertSame([
            'ok'          => false,
            'checkedFrom' => 1,
            'checkedTo'   => 6,
            'rowsChecked' => 6,
            'headSeq'     => 9,
            'headHash'    => 'h',
            'firstBroken' => ['chainSeq' => 7, 'actionLogId' => 70, 'reason' => 'row_missing'],
            'startedAt'   => '2026-11-29T10:00:00+00:00',
            'finishedAt'  => '2026-11-29T10:00:00+00:00',
        ], $result->toArray());

        self::assertSame($result, (new AuditChainVerifiedEvent($result))->result);
        self::assertSame($broken, (new AuditChainBrokenEvent($result, $broken))->broken);
    }

    public function testAnchorPayloadAndArray(): void
    {
        $anchor = new ChainAnchor('v1', 3, 'h', 2, new DateTimeImmutable('2026-11-29T00:00:00+00:00'), 'c2ln', 'k1', 'ed25519', 1, 0);

        self::assertSame('{"algo":"v1","checkpointCount":1,"createdAt":"2026-11-29T00:00:00+00:00","headHash":"h","headSeq":3,"keyId":"k1","redactionCount":0,"rowCount":2}', $anchor->payload());
        self::assertSame('ed25519', $anchor->toArray()['signatureAlgorithm']);
        self::assertSame('c2ln', $anchor->toArray()['signature']);
        self::assertEquals($anchor, ChainAnchor::fromArray($anchor->toArray()));
        self::assertEquals($anchor, ChainAnchor::fromArray(['createdAt' => '2026-11-29T01:00:00+01:00'] + $anchor->toArray()));
        self::assertSame($anchor, (new AuditChainAnchoredEvent($anchor))->anchor);
    }

    public function testSmallValueObjects(): void
    {
        $genesis = ChainHead::genesis();
        self::assertSame(0, $genesis->chainSeq);
        self::assertSame(SealAlgorithm::GENESIS_HASH, $genesis->hash);
        self::assertNull($genesis->sealedAt);

        $at = new DateTimeImmutable();
        self::assertSame('r', (new AuditCheckpoint(3, 2, 'h', 1, 'r', null, $at))->reason);
        self::assertSame(5, (new SealRecord(5, 6, 'p', 'r', null, 'v1', $at, null))->chainSeq);
        self::assertSame(SealFieldMap::DEFAULT_PERSONAL, (new SealFieldMap())->personal);
        self::assertSame(3, (new SealAuditChainMessage(3))->limit);
        self::assertSame(2, (new VerifyAuditChainMessage(2, 4))->fromSeq);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidAnchors(): iterable
    {
        $valid = (new ChainAnchor('v1', 1, 'h', 1, new DateTimeImmutable('2026-11-29T00:00:00+00:00')))->toArray();

        yield 'missing string' => [['algo' => null] + $valid, 'algo'];
        yield 'missing integer' => [['headSeq' => '1'] + $valid, 'headSeq'];
        yield 'bad optional' => [['signature' => 5] + $valid, 'signature'];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('invalidAnchors')]
    public function testAnchorFromArrayRejectsBadFields(array $data, string $field): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"' . $field . '"');
        ChainAnchor::fromArray($data);
    }

    public function testLockedExceptionCodes(): void
    {
        $fresh = new SealLockedException();
        self::assertSame('CONFLICT_001', $fresh->conflictCode());
        self::assertSame(5, $fresh->retryAfterSeconds);

        $previous  = new RuntimeException('x');
        $committed = new SealLockedException(1, 'm', true, $previous);
        self::assertSame('CONFLICT_002', $committed->conflictCode());
        self::assertSame($previous, $committed->getPrevious());
    }
}

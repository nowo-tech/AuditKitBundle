<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Tests\Unit\Seal;

use Nowo\AuditKitBundle\Seal\NullAuditChain;
use Nowo\AuditKitBundle\Seal\SealAlgorithm;
use PHPUnit\Framework\TestCase;

final class NullAuditChainTest extends TestCase
{
    public function testEverythingIsAnEmptyChain(): void
    {
        $chain = new NullAuditChain();

        self::assertFalse($chain->enabled());
        self::assertSame(0, $chain->seal()->sealed);
        $verification = $chain->verify(3);
        self::assertTrue($verification->ok);
        self::assertSame(3, $verification->checkedFrom);
        self::assertSame(0, $verification->rowsChecked);
        self::assertSame(1, $chain->verify()->checkedFrom);
        self::assertSame(0, $chain->redact([1]));
        self::assertSame(0, $chain->redactInvolving(1));
        self::assertSame(SealAlgorithm::GENESIS_HASH, $chain->head()->hash);
        self::assertSame(0, $chain->unsealedCount());
        self::assertNull($chain->sealOf(1));
        self::assertNull($chain->latestCheckpoint());
        self::assertSame([], $chain->checkpoints());
        self::assertNull($chain->latestAnchor());
        self::assertSame(0, $chain->anchor()->headSeq);
        self::assertNull($chain->anchor()->signature);
        $anchored = $chain->verifyAnchor($chain->anchor());
        self::assertTrue($anchored->ok);
        self::assertSame(0, $anchored->checkedFrom);
    }

    public function testCheckpointOnlyRunsTheDelete(): void
    {
        $chain = new NullAuditChain();
        $seen  = null;

        self::assertNull($chain->checkpoint('retention_purge', 7, static function (callable $keepAlive) use (&$seen): int {
            $keepAlive();
            $seen = true;

            return 3;
        }));
        self::assertTrue($seen);
        self::assertNull($chain->checkpoint('x'));
    }
}

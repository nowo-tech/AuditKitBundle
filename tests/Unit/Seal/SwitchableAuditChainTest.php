<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Tests\Unit\Seal;

use DateTimeImmutable;
use Nowo\AuditKitBundle\Seal\ChainAnchor;
use Nowo\AuditKitBundle\Seal\NullAuditChain;
use Nowo\AuditKitBundle\Seal\SealActivation;
use Nowo\AuditKitBundle\Seal\SealAlgorithm;
use Nowo\AuditKitBundle\Seal\SwitchableAuditChain;
use Nowo\AuditKitBundle\Tests\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

use function str_repeat;

/** ZES-AK-L1: integrity checks answered while the chain is inactive log `audit.chain.inactive`. */
final class SwitchableAuditChainTest extends TestCase
{
    public function testInactiveIntegrityChecksLogAWarning(): void
    {
        $logger = new RecordingLogger();
        $chain  = $this->chain(false, $logger);

        self::assertTrue($chain->verify(1)->ok);
        self::assertTrue($chain->verifyAnchor(new ChainAnchor(SealAlgorithm::V1, 5, str_repeat('a', 64), 5, new DateTimeImmutable()))->ok);
        self::assertSame(0, $chain->anchor(true)->headSeq);
        self::assertSame(0, $chain->seal()->sealed);

        self::assertCount(3, $logger->records);
        $operations = [];
        foreach ($logger->records as [$level, $message, $context]) {
            self::assertSame(LogLevel::WARNING, $level);
            self::assertStringStartsWith('audit.chain.inactive', (string) $message);
            $operations[] = $context['operation'] ?? null;
        }
        self::assertSame(['verify', 'verify_anchor', 'anchor'], $operations);
    }

    public function testActiveChecksDoNotLogTheInactiveWarning(): void
    {
        $logger = new RecordingLogger();
        $chain  = $this->chain(true, $logger);

        $chain->verify();
        $chain->verifyAnchor(new ChainAnchor(SealAlgorithm::V1, 0, SealAlgorithm::GENESIS_HASH, 0, new DateTimeImmutable()));
        $chain->anchor();

        self::assertSame([], $logger->records);
    }

    public function testWithoutALoggerInactiveChecksStillAnswer(): void
    {
        $null  = new NullAuditChain();
        $chain = new SwitchableAuditChain(new SealActivation(false), $null, $null, $null, $null, $null, $null);

        self::assertTrue($chain->verify()->ok);
        self::assertFalse($chain->enabled());
    }

    private function chain(bool $active, RecordingLogger $logger): SwitchableAuditChain
    {
        $null = new NullAuditChain();

        return new SwitchableAuditChain(new SealActivation($active, true), $null, $null, $null, $null, $null, $null, $logger);
    }
}

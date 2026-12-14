<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Tests\Unit\ActionLog\Command;

use DateTimeImmutable;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\AuditKitBundle\ActionLog\ActionLogRepository;
use Nowo\AuditKitBundle\ActionLog\Command\PurgeActionLogCommand;
use Nowo\AuditKitBundle\Settings\AuditKitConfig;
use Nowo\AuditKitBundle\Tests\Integration\Kernel\Entity\KernelActionLog;
use Nowo\AuditKitBundle\Tests\Support\MutableConfigProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** REQ-RUNTIME-004 (2.5): the purge command asks the settings port on every run. */
final class PurgeActionLogCommandSettingsTest extends TestCase
{
    public function testTheDefaultsComeFromThePortOnEveryRunWithoutRebuildingTheCommand(): void
    {
        $seen       = [];
        $repository = $this->createMock(ActionLogRepository::class);
        $repository->method('purgeBefore')->willReturnCallback(static function (DateTimeImmutable $before, ?array $actions, int $batch) use (&$seen): int {
            $seen[] = [$before->format('Y-m-d'), $actions, $batch];

            return 0;
        });
        $provider = new MutableConfigProvider(new AuditKitConfig(30, 100));
        $tester   = $this->tester($repository, $provider);

        self::assertSame(Command::SUCCESS, $tester->execute(['--all-actions' => true]));
        $provider->config = new AuditKitConfig(10, 7);
        self::assertSame(Command::SUCCESS, $tester->execute(['--all-actions' => true]));
        // An explicit option still wins over the port.
        self::assertSame(Command::SUCCESS, $tester->execute(['--all-actions' => true, '--older-than-days' => '5', '--batch-size' => '3']));

        self::assertSame([['2026-06-01', null, 100], ['2026-06-21', null, 7], ['2026-06-26', null, 3]], $seen);
        self::assertSame(3, $provider->calls);
    }

    public function testAnInvalidRetentionFailsClosedAndDeletesNothing(): void
    {
        $repository = $this->createMock(ActionLogRepository::class);
        $repository->expects(self::never())->method('purgeBefore');
        $tester = $this->tester($repository, new MutableConfigProvider(new AuditKitConfig(0, 100)));

        self::assertSame(Command::INVALID, $tester->execute(['--all-actions' => true]));
        self::assertStringContainsString('nothing was deleted', $tester->getDisplay());
    }

    public function testAnExplicitRetentionStillRunsWhenTheStoredOneIsInvalid(): void
    {
        $repository = $this->createMock(ActionLogRepository::class);
        $repository->expects(self::once())->method('purgeBefore')->willReturn(2);
        $tester = $this->tester($repository, new MutableConfigProvider(new AuditKitConfig(null)));

        self::assertSame(Command::SUCCESS, $tester->execute(['--all-actions' => true, '--older-than-days' => '20']));
        self::assertStringContainsString('2 row(s) older than 20 days purged', $tester->getDisplay());
    }

    public function testWithoutAPortTheConstructorDefaultsApply(): void
    {
        $repository = $this->createMock(ActionLogRepository::class);
        $repository->expects(self::once())->method('purgeBefore')->with(self::anything(), null, 55)->willReturn(1);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getRepository')->willReturn($repository);

        $tester = new CommandTester(new PurgeActionLogCommand($registry, KernelActionLog::class, [], 40, 55, new MockClock('2026-07-01 00:00:00')));
        self::assertSame(Command::SUCCESS, $tester->execute(['--all-actions' => true]));
        self::assertStringContainsString('older than 40 days', $tester->getDisplay());
    }

    /**
     * @param ActionLogRepository<KernelActionLog> $repository
     */
    private function tester(ActionLogRepository $repository, MutableConfigProvider $provider): CommandTester
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getRepository')->willReturn($repository);

        return new CommandTester(new PurgeActionLogCommand($registry, KernelActionLog::class, [], 90, 1000, new MockClock('2026-07-01 00:00:00'), null, $provider));
    }
}

<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Tests\Integration\Seal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MariaDB1060Platform;
use Doctrine\DBAL\Platforms\MySQL80Platform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\ORM\Tools\SchemaTool;
use InvalidArgumentException;
use Nowo\AuditKitBundle\ActionLog\Command\PurgeActionLogCommand;
use Nowo\AuditKitBundle\Seal\AuditChainAnchorInterface;
use Nowo\AuditKitBundle\Seal\AuditChainReaderInterface;
use Nowo\AuditKitBundle\Seal\AuditChainVerifierInterface;
use Nowo\AuditKitBundle\Seal\AuditCheckpoint;
use Nowo\AuditKitBundle\Seal\AuditCheckpointWriterInterface;
use Nowo\AuditKitBundle\Seal\AuditRedactorInterface;
use Nowo\AuditKitBundle\Seal\AuditSealerInterface;
use Nowo\AuditKitBundle\Seal\BreakReason;
use Nowo\AuditKitBundle\Seal\BrokenLink;
use Nowo\AuditKitBundle\Seal\CanonicalForm;
use Nowo\AuditKitBundle\Seal\Command\AnchorAuditChainCommand;
use Nowo\AuditKitBundle\Seal\Command\SealAuditChainCommand;
use Nowo\AuditKitBundle\Seal\Command\VerifyAuditChainCommand;
use Nowo\AuditKitBundle\Seal\Dbal\DbalAuditSealer;
use Nowo\AuditKitBundle\Seal\Dbal\SealSchemaListener;
use Nowo\AuditKitBundle\Seal\Event\AuditChainAnchoredEvent;
use Nowo\AuditKitBundle\Seal\Event\AuditChainBrokenEvent;
use Nowo\AuditKitBundle\Seal\Event\AuditChainVerifiedEvent;
use Nowo\AuditKitBundle\Seal\Messenger\SealAuditChainMessage;
use Nowo\AuditKitBundle\Seal\Messenger\VerifyAuditChainMessage;
use Nowo\AuditKitBundle\Seal\SealAlgorithm;
use Nowo\AuditKitBundle\Seal\SealLockedException;
use Nowo\AuditKitBundle\Seal\SealRunResult;
use Nowo\AuditKitBundle\Seal\SealSchema;
use Nowo\AuditKitBundle\Seal\Signing\Ed25519SealKeyProvider;
use Nowo\AuditKitBundle\Seal\Signing\HmacSealKeyProvider;
use Nowo\AuditKitBundle\Seal\VerificationResult;
use Nowo\AuditKitBundle\Tests\Integration\Kernel\Entity\KernelActionLog;
use Nowo\AuditKitBundle\Tests\Integration\Kernel\Entity\KernelUser;
use Nowo\AuditKitBundle\Tests\Support\LockFailures;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use stdClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Throwable;

use function base64_decode;
use function base64_encode;
use function json_decode;
use function microtime;
use function sodium_crypto_sign_keypair;
use function sodium_crypto_sign_secretkey;

/**
 * The hash chain end to end on a real kernel (in-memory SQLite): sealing, verification of every break reason,
 * checkpoints under the seal lock (purge included), redaction, anchors, commands and messages. The kernel is kept
 * alive across calls (FrankenPHP worker mode without reset).
 */
final class SealKernelTest extends TestCase
{
    private SealTestKernel $kernel;

    private EntityManagerInterface $em;

    private Connection $connection;

    protected function tearDown(): void
    {
        if (isset($this->kernel)) {
            $this->kernel->shutdown();
        }
    }

    public function testSealsRowsInIdOrderAndVerifies(): void
    {
        $this->boot();
        $alice = $this->user('alice');
        $ids   = $this->log(3, $alice);

        $result = $this->sealer()->seal();
        self::assertSame(3, $result->sealed);
        self::assertFalse($result->locked);
        self::assertSame(3, $result->headSeq);

        $seals = $this->connection->fetchAllAssociative('SELECT * FROM nowo_audit_seal ORDER BY chain_seq');
        self::assertSame($ids, array_map(static fn (array $row): int => (int) $row['action_log_id'], $seals));
        self::assertSame(SealAlgorithm::GENESIS_HASH, $seals[0]['prev_hash']);
        self::assertSame($seals[0]['row_hash'], $seals[1]['prev_hash']);
        self::assertSame('v1', $seals[2]['algo']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $seals[0]['row_salt']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $seals[0]['pii_digest']);

        $verification = $this->verifier()->verify();
        self::assertTrue($verification->ok);
        self::assertSame(1, $verification->checkedFrom);
        self::assertSame(3, $verification->checkedTo);
        self::assertSame(3, $verification->rowsChecked);
        self::assertSame($result->headHash, $verification->headHash);
        self::assertNull($verification->firstBroken);

        $reader = $this->reader();
        self::assertTrue($reader->enabled());
        self::assertSame(3, $reader->head()->chainSeq);
        self::assertSame($ids[2], $reader->head()->actionLogId);
        self::assertNotNull($reader->head()->sealedAt);
        self::assertSame(0, $reader->unsealedCount());
        $record = $reader->sealOf($ids[1]);
        self::assertNotNull($record);
        self::assertSame(2, $record->chainSeq);
        self::assertSame($seals[1]['row_hash'], $record->rowHash);
        self::assertNull($record->redactedAt);
        self::assertNull($reader->sealOf(999999));

        // A second run has nothing to seal; new rows continue the chain.
        self::assertSame(0, $this->sealer()->seal()->sealed);
        $this->log(2, $alice);
        self::assertSame(2, $reader->unsealedCount());
        self::assertSame(1, $this->sealer()->seal(1)->sealed);
        self::assertSame(1, $this->sealer()->seal()->sealed);
        self::assertTrue($this->verifier()->verify()->ok);
    }

    public function testTheCanonicalFormIsTheDocumentedOne(): void
    {
        $this->boot();
        $alice = $this->user('alice');
        $row   = new KernelActionLog();
        $row->setAction('settings.saved')->setActor($alice)->setScope('p-1')->setIpAddress('10.0.0.1')
            ->setContext(['b' => 1, 'a' => ['y' => 2, 'x' => 1]])->setChanges(['title' => ['old' => 'a', 'new' => 'b']])
            ->setCorrelationId('corr-1');
        $this->em->persist($row);
        $this->em->flush();
        $this->sealer()->seal();

        $seal      = $this->connection->fetchAssociative('SELECT * FROM nowo_audit_seal');
        $createdAt = $row->getCreatedAt()->format('Y-m-d H:i:s') . '.000000';
        self::assertIsArray($seal);
        $digest = CanonicalForm::piiDigest((string) $seal['row_salt'], [
            'actor'     => (string) $alice->id,
            'ipAddress' => '10.0.0.1',
            'context'   => '{"a":{"x":1,"y":2},"b":1}',
            'changes'   => '{"title":{"new":"b","old":"a"}}',
        ]);
        self::assertSame($digest, $seal['pii_digest']);
        $canonical = CanonicalForm::row(1, (int) $row->getId(), [
            'action'        => 'settings.saved',
            'scope'         => 'p-1',
            'correlationId' => 'corr-1',
            'createdAt'     => $createdAt,
            'changes#keys'  => '["title"]',
        ], $digest);
        self::assertSame(CanonicalForm::rowHash(SealAlgorithm::GENESIS_HASH, $canonical), $seal['row_hash']);
    }

    public function testEditingAPlainColumnBreaksTheChainAtThatRow(): void
    {
        $this->boot();
        $ids = $this->log(3, $this->user('alice'));
        $this->sealer()->seal();

        $this->connection->executeStatement("UPDATE kernel_action_log SET action = 'tampered' WHERE id = ?", [$ids[1]]);
        $result = $this->verifier()->verify();

        self::assertFalse($result->ok);
        self::assertEquals(new BrokenLink(2, $ids[1], BreakReason::RowHashMismatch), $result->firstBroken);
        self::assertSame(1, $result->rowsChecked);
        self::assertSame(1, $result->checkedTo);

        $events = $this->events();
        self::assertCount(2, $events);
        self::assertInstanceOf(AuditChainVerifiedEvent::class, $events[0]);
        self::assertInstanceOf(AuditChainBrokenEvent::class, $events[1]);
        self::assertSame(2, $events[1]->broken->chainSeq);

        $tester = new CommandTester($this->application()->find(VerifyAuditChainCommand::NAME));
        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('chain_seq 2', $tester->getDisplay());
        self::assertStringContainsString('row_hash_mismatch', $tester->getDisplay());
    }

    public function testEditingAPersonalColumnFailsItsDigest(): void
    {
        $this->boot();
        $ids = $this->log(2, $this->user('alice'));
        $this->sealer()->seal();

        $this->connection->executeStatement("UPDATE kernel_action_log SET ip_address = '1.2.3.4' WHERE id = ?", [$ids[0]]);

        self::assertEquals(new BrokenLink(1, $ids[0], BreakReason::PiiDigestMismatch), $this->verifier()->verify()->firstBroken);
    }

    public function testASaltRemovedWithoutRedactionFailsTheDigest(): void
    {
        $this->boot();
        $ids = $this->log(1, $this->user('alice'));
        $this->sealer()->seal();

        $this->connection->executeStatement('UPDATE nowo_audit_seal SET row_salt = NULL');

        self::assertEquals(new BrokenLink(1, $ids[0], BreakReason::PiiDigestMismatch), $this->verifier()->verify()->firstBroken);
    }

    public function testRewrittenPrevHashGapsAndMissingRowsAreNamed(): void
    {
        $this->boot();
        $ids = $this->log(4, $this->user('alice'));
        $this->sealer()->seal();

        $this->connection->executeStatement("UPDATE nowo_audit_seal SET prev_hash = 'x' WHERE chain_seq = 3");
        self::assertEquals(new BrokenLink(3, $ids[2], BreakReason::PrevHashMismatch), $this->verifier()->verify()->firstBroken);

        $this->connection->executeStatement('DELETE FROM nowo_audit_seal WHERE chain_seq = 3');
        self::assertEquals(new BrokenLink(3, null, BreakReason::SeqGap), $this->verifier()->verify()->firstBroken);

        // Every row of a limited range is gone.
        self::assertEquals(new BrokenLink(3, null, BreakReason::SeqGap), $this->verifier()->verify(3, 1)->firstBroken);

        // The first rows of the range are gone.
        $this->connection->executeStatement('DELETE FROM nowo_audit_seal WHERE chain_seq IN (1, 2)');
        self::assertEquals(new BrokenLink(1, null, BreakReason::SeqGap), $this->verifier()->verify()->firstBroken);
    }

    public function testADeletedLogRowAboveTheCheckpointIsMissing(): void
    {
        $this->boot();
        $ids = $this->log(3, $this->user('alice'));
        $this->sealer()->seal();

        $this->connection->executeStatement('DELETE FROM kernel_action_log WHERE id = ?', [$ids[1]]);

        self::assertEquals(new BrokenLink(2, $ids[1], BreakReason::RowMissing), $this->verifier()->verify()->firstBroken);
    }

    public function testCheckpointThenDeleteKeepsTheChainVerifiableAlsoFromGenesis(): void
    {
        $this->boot();
        $alice = $this->user('alice');
        $ids   = $this->log(5, $alice);
        $this->sealer()->seal();
        $later = $this->log(1, $alice);

        $checkpoint = $this->checkpoints()->checkpoint('project_history_clear', 42, function (AuditCheckpoint $checkpoint) use ($ids): int {
            // While the lock is held the sealer cannot run.
            self::assertTrue($this->sealer()->seal()->locked);

            return (int) $this->connection->executeStatement('DELETE FROM kernel_action_log WHERE id IN (?, ?, ?)', [$ids[0], $ids[2], $ids[4]]);
        });

        self::assertInstanceOf(AuditCheckpoint::class, $checkpoint);
        self::assertSame(5, $checkpoint->upToSeq);
        self::assertSame(5, $checkpoint->rowCount);
        self::assertSame('42', $checkpoint->actor);
        self::assertSame('project_history_clear', $checkpoint->reason);
        self::assertSame($this->reader()->head()->hash, $checkpoint->headHash);

        self::assertSame(1, $this->sealer()->seal()->sealed);
        self::assertSame($later[0], $this->reader()->head()->actionLogId);

        $default = $this->verifier()->verify();
        self::assertTrue($default->ok);
        self::assertSame(6, $default->checkedFrom);
        self::assertSame(1, $default->rowsChecked);

        // Full walk from genesis: missing rows up to the checkpoint are accepted.
        $progress = [];
        $full     = $this->verifier()->verify(1, null, static function (int $checkedTo, int $head) use (&$progress): void {
            $progress[] = [$checkedTo, $head];
        });
        self::assertTrue($full->ok);
        self::assertSame(6, $full->rowsChecked);
        self::assertSame([[6, 6]], $progress);

        // From the middle: the previous row's hash is read from the seal table.
        self::assertTrue($this->verifier()->verify(3, 2)->ok);
        self::assertSame(4, $this->verifier()->verify(3, 2)->checkedTo);

        $latest = $this->reader()->latestCheckpoint();
        self::assertNotNull($latest);
        self::assertSame($checkpoint->id, $latest->id);
        self::assertCount(1, $this->reader()->checkpoints());
    }

    public function testAMissingPreviousSealRowFailsTheFirstRowOfARange(): void
    {
        $this->boot();
        $ids = $this->log(3, $this->user('alice'));
        $this->sealer()->seal();
        $this->connection->executeStatement('DELETE FROM nowo_audit_seal WHERE chain_seq = 1');

        self::assertEquals(new BrokenLink(2, $ids[1], BreakReason::PrevHashMismatch), $this->verifier()->verify(2)->firstBroken);
    }

    public function testCheckpointWithNothingDeletedLeavesNoCheckpoint(): void
    {
        $this->boot();
        $this->log(2, $this->user('alice'));
        $this->sealer()->seal();

        self::assertNull($this->checkpoints()->checkpoint('retention_purge', null, static fn (): int => 0));
        self::assertNull($this->reader()->latestCheckpoint());

        $plain = $this->checkpoints()->checkpoint('field_change');
        self::assertInstanceOf(AuditCheckpoint::class, $plain);
        self::assertNull($plain->actor);
        self::assertSame(3, $this->verifier()->verify()->checkedFrom);
    }

    public function testCheckpointReasonIsBounded(): void
    {
        $this->boot();

        $this->expectException(InvalidArgumentException::class);
        $this->checkpoints()->checkpoint('');
    }

    public function testCheckpointFailsWithConflictWhileTheLockIsHeld(): void
    {
        $this->boot();
        $lock = $this->holdSealLock();

        try {
            $this->checkpoints()->checkpoint('retention_purge');
            self::fail('A busy seal lock must fail the checkpoint.');
        } catch (SealLockedException $locked) {
            self::assertSame(SealLockedException::CODE, $locked->conflictCode());
            self::assertSame(5, $locked->retryAfterSeconds);
        } finally {
            $lock->release();
        }

        self::assertNull($this->reader()->latestCheckpoint());
    }

    public function testCheckpointWaitsForTheLockUpToTheConfiguredSeconds(): void
    {
        $this->boot(['lock_wait_seconds' => 1]);
        $lock  = $this->holdSealLock();
        $start = microtime(true);

        try {
            $this->checkpoints()->checkpoint('retention_purge');
            self::fail('A busy seal lock must fail the checkpoint.');
        } catch (SealLockedException) {
            self::assertGreaterThanOrEqual(0.9, microtime(true) - $start);
        } finally {
            $lock->release();
        }
    }

    public function testPurgeWritesItsCheckpointOnlyWhenItDeletes(): void
    {
        $this->boot();
        $alice = $this->user('alice');
        $old   = $this->log(2, $alice, 'page.viewed');
        $this->log(1, $alice, 'login');
        $this->connection->executeStatement("UPDATE kernel_action_log SET created_at = '2000-01-01 00:00:00' WHERE id IN (?, ?)", [$old[0], $old[1]]);
        $this->sealer()->seal();

        $tester = new CommandTester($this->application()->find(PurgeActionLogCommand::NAME));
        self::assertSame(0, $tester->execute(['--action' => ['page.viewed']]));
        $checkpoint = $this->reader()->latestCheckpoint();
        self::assertNotNull($checkpoint);
        self::assertSame(PurgeActionLogCommand::CHECKPOINT_REASON, $checkpoint->reason);
        self::assertSame(3, $checkpoint->upToSeq);
        self::assertTrue($this->verifier()->verify(1)->ok);

        self::assertSame(0, $tester->execute(['--action' => ['page.viewed']]));
        self::assertCount(1, $this->reader()->checkpoints());

        $lock = $this->holdSealLock();
        try {
            self::assertSame(PurgeActionLogCommand::EXIT_CONFLICT, $tester->execute(['--action' => ['page.viewed']]));
            self::assertStringContainsString('CONFLICT_001', $tester->getDisplay());
        } finally {
            $lock->release();
        }
    }

    public function testRedactionKeepsTheChainAndDropsTheSalt(): void
    {
        $this->boot();
        $alice = $this->user('alice');
        $bob   = $this->user('bob');
        $ids   = $this->log(2, $alice);
        $bobs  = $this->log(2, $bob);
        $this->sealer()->seal();

        $this->connection->executeStatement("UPDATE kernel_action_log SET ip_address = NULL, context = '[]' WHERE id = ?", [$ids[0]]);
        self::assertSame(1, $this->redactor()->redact([$ids[0], $ids[0]]));
        self::assertSame(0, $this->redactor()->redact([$ids[0]]));
        self::assertSame(0, $this->redactor()->redact([]));

        $seal = $this->connection->fetchAssociative('SELECT row_salt, redacted_at FROM nowo_audit_seal WHERE action_log_id = ?', [$ids[0]]);
        self::assertIsArray($seal);
        self::assertNull($seal['row_salt']);
        self::assertNotNull($seal['redacted_at']);
        self::assertNotNull($this->reader()->sealOf($ids[0])?->redactedAt);
        self::assertTrue($this->verifier()->verify()->ok);

        // Deleting a user: redact its rows first, then the foreign key nulls actor_id.
        self::assertSame(2, $this->redactor()->redactInvolving((int) $bob->id));
        self::assertSame(0, $this->redactor()->redactInvolving((string) $bob->id));
        $this->connection->executeStatement('UPDATE kernel_action_log SET actor_id = NULL WHERE id IN (?, ?)', $bobs);
        self::assertTrue($this->verifier()->verify()->ok);

        // Without redaction the nulled actor is a digest mismatch.
        $this->connection->executeStatement('UPDATE kernel_action_log SET actor_id = NULL WHERE id = ?', [$ids[1]]);
        self::assertEquals(new BrokenLink(2, $ids[1], BreakReason::PiiDigestMismatch), $this->verifier()->verify()->firstBroken);
    }

    /**
     * Race of the review: the sealer holds the lock (reading a batch) while an eraser rewrites a row and redacts it.
     * The redaction cannot slip in before the seal commits: it fails with CONFLICT_001 (or, with a wait, runs after
     * the seal), so the salt of the old values never survives.
     */
    public function testRedactionNeverRunsWhileTheSealerHoldsTheLock(): void
    {
        $this->boot();
        $alice = $this->user('alice');
        $ids   = $this->log(1, $alice);

        $lock = $this->holdSealLock();
        $this->connection->executeStatement('UPDATE kernel_action_log SET ip_address = NULL WHERE id = ?', [$ids[0]]);
        try {
            $this->redactor()->redact($ids);
            self::fail('Redaction must wait for the seal lock.');
        } catch (SealLockedException $locked) {
            self::assertSame('CONFLICT_001', $locked->conflictCode());
        }
        try {
            $this->redactor()->redactInvolving((int) $alice->id);
            self::fail('Redaction must wait for the seal lock.');
        } catch (SealLockedException) {
        }
        $lock->release();

        $this->sealer()->seal();
        self::assertSame(1, $this->redactor()->redact($ids));
        self::assertTrue($this->verifier()->verify()->ok);
        self::assertNull($this->connection->fetchOne('SELECT row_salt FROM nowo_audit_seal'));
    }

    public function testABusySealerReturnsAtOnce(): void
    {
        $this->boot();
        $this->log(1, $this->user('alice'));
        $lock = $this->holdSealLock();

        try {
            $result = $this->sealer()->seal();
            self::assertTrue($result->locked);
            self::assertSame(0, $result->sealed);

            $tester = new CommandTester($this->application()->find(SealAuditChainCommand::NAME));
            self::assertSame(0, $tester->execute([]));
            self::assertStringContainsString('holds the lock', $tester->getDisplay());
        } finally {
            $lock->release();
        }
    }

    public function testRowsYoungerThanTheSettlePeriodWait(): void
    {
        $this->boot(['settle_seconds' => 3600]);
        $this->log(2, $this->user('alice'));

        self::assertSame(0, $this->sealer()->seal()->sealed);
        self::assertSame(2, $this->reader()->unsealedCount());
    }

    public function testStartAfterIdAndLateRowsInsideTheLookBack(): void
    {
        $this->boot(['start_after_id' => 1, 'lookback_ids' => 5]);
        $ids = $this->log(4, $this->user('alice'));
        self::assertSame(1, $ids[0]);

        self::assertSame(3, $this->sealer()->seal()->sealed);
        self::assertSame(0, $this->reader()->unsealedCount());
        self::assertNull($this->reader()->sealOf(1));

        // A row committed late with a lower id (here: its seal row removed and the chain re-based) is picked up.
        $this->connection->executeStatement('DELETE FROM nowo_audit_seal WHERE action_log_id = 4');
        self::assertSame(1, $this->sealer()->seal()->sealed);
        self::assertTrue($this->verifier()->verify()->ok);
    }

    public function testNoPersonalFieldsMeansNoSaltAndNoDigest(): void
    {
        $this->boot(['fields' => ['plain' => ['id', 'action', 'createdAt', 'unknownField'], 'keys' => [], 'personal' => []]]);
        $ids = $this->log(2, $this->user('alice'));
        $this->sealer()->seal();

        $seal = $this->connection->fetchAssociative('SELECT row_salt, pii_digest FROM nowo_audit_seal WHERE chain_seq = 1');
        self::assertSame(['row_salt' => null, 'pii_digest' => null], $seal);
        self::assertTrue($this->verifier()->verify()->ok);

        // Personal columns are outside the chain now.
        $this->connection->executeStatement("UPDATE kernel_action_log SET ip_address = '9.9.9.9' WHERE id = ?", [$ids[0]]);
        self::assertTrue($this->verifier()->verify()->ok);
    }

    public function testTenThousandRowsSealAndVerifyFast(): void
    {
        $this->boot(['batch_size' => 1000, 'verify_batch_size' => 2000]);
        $this->bulkInsert(10000);

        $start  = microtime(true);
        $result = $this->sealer()->seal();
        self::assertSame(10000, $result->sealed);
        self::assertLessThan(10.0, microtime(true) - $start);

        $start        = microtime(true);
        $verification = $this->verifier()->verify(1);
        self::assertTrue($verification->ok);
        self::assertSame(10000, $verification->rowsChecked);
        self::assertLessThan(10.0, microtime(true) - $start);
    }

    public function testAConcurrentSealerConflictRollsTheBatchBack(): void
    {
        $this->boot(['batch_size' => 2]);
        $this->log(5, $this->user('alice'));
        self::assertSame(2, $this->sealer()->seal(2)->sealed);

        $this->faults()->duplicate = true;
        try {
            $this->sealer()->seal();
            self::fail('A duplicate chain position must stop the run.');
        } catch (SealLockedException $conflict) {
            self::assertSame('CONFLICT_001', $conflict->conflictCode());
        }
        self::assertSame(2, $this->reader()->head()->chainSeq);

        // A failure after a committed batch: CONFLICT_002, through the command (exit 75).
        $this->faults()->skip      = 1;
        $this->faults()->duplicate = true;
        $tester                    = new CommandTester($this->application()->find(SealAuditChainCommand::NAME));
        self::assertSame(SealAuditChainCommand::EXIT_CONFLICT, $tester->execute([]));
        self::assertStringContainsString('CONFLICT_002', $tester->getDisplay());
        self::assertSame(4, $this->reader()->head()->chainSeq);
        self::assertTrue($this->verifier()->verify()->ok);
    }

    public function testATransientFailureIsAConflictAndOtherFailuresAreRethrown(): void
    {
        $this->boot();
        $this->log(1, $this->user('alice'));

        $this->faults()->failure = LockFailures::deadlock();
        try {
            $this->sealer()->seal();
            self::fail('A deadlock must stop the run.');
        } catch (SealLockedException $conflict) {
            self::assertFalse($conflict->committed);
            self::assertInstanceOf(Throwable::class, $conflict->getPrevious());
        }

        $this->faults()->failure = new RuntimeException('disk full');
        try {
            $this->sealer()->seal();
            self::fail('Other failures are rethrown.');
        } catch (RuntimeException $failure) {
            self::assertSame('disk full', $failure->getMessage());
        }

        self::assertSame(1, $this->sealer()->seal()->sealed);
    }

    public function testCommandsAndMessages(): void
    {
        $this->boot();
        $this->log(3, $this->user('alice'));
        $app = $this->application();

        $seal = new CommandTester($app->find(SealAuditChainCommand::NAME));
        self::assertSame(2, $seal->execute(['--limit' => '0']));
        self::assertSame(0, $seal->execute(['--limit' => '2']));
        self::assertStringContainsString('2 row(s) sealed', $seal->getDisplay());

        $verify = new CommandTester($app->find(VerifyAuditChainCommand::NAME));
        self::assertSame(2, $verify->execute(['--from' => '0']));
        self::assertSame(2, $verify->execute(['--limit' => '0']));
        self::assertSame(0, $verify->execute(['--from' => '1', '--limit' => '1']));
        self::assertStringContainsString('1 row(s) verified', $verify->getDisplay());

        $bus = $this->kernel->getContainer()->get('test.seal.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $sealed = $bus->dispatch(new SealAuditChainMessage())->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(SealRunResult::class, $sealed);
        self::assertSame(1, $sealed->sealed);
        $verified = $bus->dispatch(new VerifyAuditChainMessage(1))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(VerificationResult::class, $verified);
        self::assertSame(3, $verified->rowsChecked);
    }

    public function testUnsignedAnchorOncePerDay(): void
    {
        $this->boot();
        $this->log(2, $this->user('alice'));
        $this->sealer()->seal();

        $anchor = $this->anchor()->anchor();
        self::assertSame(2, $anchor->headSeq);
        self::assertSame($this->reader()->head()->hash, $anchor->headHash);
        self::assertNull($anchor->signature);
        self::assertNull($anchor->keyId);
        self::assertEquals($anchor, $this->anchor()->anchor());
        self::assertEquals($anchor, $this->reader()->latestAnchor());
        self::assertCount(1, array_filter($this->events(), static fn (object $event): bool => $event instanceof AuditChainAnchoredEvent));

        $tester = new CommandTester($this->application()->find(AnchorAuditChainCommand::NAME));
        self::assertSame(0, $tester->execute(['--force' => true]));
        $json = json_decode($tester->getDisplay(), true);
        self::assertIsArray($json);
        self::assertSame(2, $json['headSeq']);
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM nowo_audit_anchor'));
    }

    public function testHmacSignedAnchor(): void
    {
        $secret = str_repeat('k', 32);
        $this->boot(['signing' => ['algorithm' => 'hmac-sha256', 'key' => $secret, 'key_id' => 'k1']]);

        $anchor = $this->anchor()->anchor();
        self::assertSame('k1', $anchor->keyId);
        self::assertSame(HmacSealKeyProvider::ALGORITHM, $anchor->signatureAlgorithm);
        self::assertTrue((new HmacSealKeyProvider($secret, 'k1'))->verify($anchor->payload(), (string) base64_decode((string) $anchor->signature, true)));
        self::assertSame($anchor->payload(), $this->reader()->latestAnchor()?->payload());
    }

    public function testEd25519SignedAnchorChecksWithThePublicKey(): void
    {
        $secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $this->boot(['signing' => ['algorithm' => 'ed25519', 'key' => base64_encode($secret)]]);

        $anchor = $this->anchor()->anchor();
        $public = (new Ed25519SealKeyProvider(base64_encode($secret)))->publicKey();
        self::assertSame('ed25519', $anchor->signatureAlgorithm);
        self::assertTrue(Ed25519SealKeyProvider::verifyWithPublicKey($anchor->payload(), (string) base64_decode((string) $anchor->signature, true), $public));
    }

    public function testTheSchemaListenerSkipsAnotherEntityManagersSchema(): void
    {
        $this->boot();
        $schema = new Schema();
        (new SealSchemaListener(new SealSchema(), stdClass::class))
            ->postGenerateSchema(new GenerateSchemaEventArgs($this->em, $schema));

        self::assertFalse($schema->hasTable('nowo_audit_seal'));
    }

    public function testLockingReadPerPlatform(): void
    {
        $method = new ReflectionMethod(DbalAuditSealer::class, 'lockingClause');
        $sealer = (new ReflectionClass(DbalAuditSealer::class))->newInstanceWithoutConstructor();

        self::assertSame(' FOR UPDATE SKIP LOCKED', $method->invoke($sealer, new PostgreSQLPlatform()));
        self::assertSame(' FOR UPDATE SKIP LOCKED', $method->invoke($sealer, new MySQL80Platform()));
        self::assertSame(' FOR UPDATE SKIP LOCKED', $method->invoke($sealer, new MariaDB1060Platform()));
        self::assertSame(' FOR UPDATE', $method->invoke($sealer, new MySQLPlatform()));
        self::assertSame('', $method->invoke($sealer, new SQLitePlatform()));
    }

    public function testSchemaToolCreatesTheChainTables(): void
    {
        $this->boot(['table_prefix' => 'audit_chain_']);

        $tables = $this->connection->createSchemaManager()->listTableNames();
        self::assertContains('audit_chain_seal', $tables);
        self::assertContains('audit_chain_checkpoint', $tables);
        self::assertContains('audit_chain_anchor', $tables);
        self::assertTrue($this->verifier()->verify()->ok);
    }

    /**
     * @param array<string, mixed> $sealing
     */
    private function boot(array $sealing = []): void
    {
        (new Filesystem())->remove(sys_get_temp_dir() . '/nowo-audit-kit-seal-kernel');
        $this->kernel = new SealTestKernel($sealing);
        $this->kernel->boot();

        $em = $this->kernel->getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $this->em         = $em;
        $this->connection = $em->getConnection();
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
    }

    private function user(string $name): KernelUser
    {
        $user = new KernelUser($name);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    /**
     * @return list<int>
     */
    private function log(int $count, KernelUser $actor, string $action = 'item.saved'): array
    {
        $ids = [];
        for ($i = 0; $i < $count; ++$i) {
            $row = (new KernelActionLog())->setAction($action)->setActor($actor)->setIpAddress('10.0.0.' . $i)->setContext(['n' => $i]);
            $this->em->persist($row);
            $this->em->flush();
            $ids[] = (int) $row->getId();
        }

        return $ids;
    }

    private function bulkInsert(int $count): void
    {
        $this->connection->beginTransaction();
        for ($i = 0; $i < $count; $i += 500) {
            $values = [];
            $params = [];
            for ($j = $i; $j < min($count, $i + 500); ++$j) {
                $values[] = '(?, ?, ?, ?, ?)';
                $params[] = 'bulk.row';
                $params[] = '{"n":' . $j . '}';
                $params[] = 'scope-' . ($j % 7);
                $params[] = '10.1.0.' . ($j % 250);
                $params[] = '2026-01-01 10:00:00';
            }
            $this->connection->executeStatement('INSERT INTO kernel_action_log (action, context, scope, ip_address, created_at) VALUES ' . implode(', ', $values), $params);
        }
        $this->connection->commit();
    }

    private function faults(): SealFaults
    {
        $faults = $this->kernel->getContainer()->get(SealFaults::class);
        self::assertInstanceOf(SealFaults::class, $faults);

        return $faults;
    }

    private function holdSealLock(): LockInterface
    {
        $factory = $this->kernel->getContainer()->get('test.seal_lock_factory');
        self::assertInstanceOf(LockFactory::class, $factory);
        $lock = $factory->createLock('nowo_audit_kit.seal.nowo_audit_', 300);
        self::assertTrue($lock->acquire());

        return $lock;
    }

    /**
     * @return list<object>
     */
    private function events(): array
    {
        $recorder = $this->kernel->getContainer()->get(SealEventRecorder::class);
        self::assertInstanceOf(SealEventRecorder::class, $recorder);

        return $recorder->events;
    }

    private function application(): Application
    {
        $application = new Application($this->kernel);
        $application->setAutoExit(false);

        return $application;
    }

    private function sealer(): AuditSealerInterface
    {
        $service = $this->kernel->getContainer()->get('test.seal.sealer');
        self::assertInstanceOf(AuditSealerInterface::class, $service);

        return $service;
    }

    private function verifier(): AuditChainVerifierInterface
    {
        $service = $this->kernel->getContainer()->get('test.seal.verifier');
        self::assertInstanceOf(AuditChainVerifierInterface::class, $service);

        return $service;
    }

    private function checkpoints(): AuditCheckpointWriterInterface
    {
        $service = $this->kernel->getContainer()->get('test.seal.checkpoints');
        self::assertInstanceOf(AuditCheckpointWriterInterface::class, $service);

        return $service;
    }

    private function redactor(): AuditRedactorInterface
    {
        $service = $this->kernel->getContainer()->get('test.seal.redactor');
        self::assertInstanceOf(AuditRedactorInterface::class, $service);

        return $service;
    }

    private function reader(): AuditChainReaderInterface
    {
        $service = $this->kernel->getContainer()->get('test.seal.reader');
        self::assertInstanceOf(AuditChainReaderInterface::class, $service);

        return $service;
    }

    private function anchor(): AuditChainAnchorInterface
    {
        $service = $this->kernel->getContainer()->get('test.seal.anchor');
        self::assertInstanceOf(AuditChainAnchorInterface::class, $service);

        return $service;
    }
}

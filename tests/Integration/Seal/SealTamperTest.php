<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Tests\Integration\Seal;

use InvalidArgumentException;
use Nowo\AuditKitBundle\Seal\BreakReason;
use Nowo\AuditKitBundle\Seal\BrokenLink;
use Nowo\AuditKitBundle\Seal\CanonicalForm;
use Nowo\AuditKitBundle\Seal\ChainAnchor;
use Nowo\AuditKitBundle\Seal\Command\VerifyAuditChainCommand;
use Nowo\AuditKitBundle\Seal\Dbal\DbalAuditCheckpointWriter;
use Nowo\AuditKitBundle\Seal\Dbal\SealedField;
use Nowo\AuditKitBundle\Seal\Dbal\SealStore;
use Nowo\AuditKitBundle\Seal\SealAlgorithm;
use Nowo\AuditKitBundle\Seal\SealLockedException;
use Nowo\AuditKitBundle\Tests\Integration\Kernel\Entity\KernelActionLog;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

use function base64_encode;
use function file_put_contents;
use function json_encode;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * Pre-tag audit ZEK: someone with write access to the database tries to delete or rewrite sealed history through the
 * side channels (checkpoints, redaction flags, anchors, unsealed rows). Each attempt must be named by verification.
 */
final class SealTamperTest extends SealKernelTestCase
{
    private const KEY = 'tamper-test-secret-of-32-bytes!!';

    public function testAForgedCheckpointEntryBreaksTheChain(): void
    {
        $this->boot();
        $ids = $this->log(3, $this->user('alice'));
        $this->sealer()->seal();
        $head = $this->reader()->head();

        $this->connection->executeStatement('DELETE FROM kernel_action_log WHERE id = ?', [$ids[0]]);
        $this->connection->executeStatement('UPDATE nowo_audit_seal SET pruned_by = 4 WHERE chain_seq = 1');
        $this->connection->insert('nowo_audit_seal', [
            'chain_seq' => 4, 'kind' => 'checkpoint', 'prev_hash' => $head->hash, 'row_hash' => str_repeat('a', 64),
            'algo'      => 'v1', 'sealed_at' => '2026-01-01 00:00:00', 'entry_reason' => 'forged', 'entry_up_to' => 3,
        ]);

        self::assertEquals(new BrokenLink(4, null, BreakReason::RowHashMismatch), $this->verifier()->verify(1)->firstBroken);
    }

    public function testACheckpointEntryWithAComputedHashButNoSignatureIsRejected(): void
    {
        $this->boot(['signing' => ['algorithm' => 'hmac-sha256', 'key' => self::KEY]]);
        $ids = $this->log(3, $this->user('alice'));
        $this->sealer()->seal();
        $head = $this->reader()->head();

        // The attacker computes a perfectly valid entry: only the signature is missing.
        $this->connection->executeStatement('DELETE FROM kernel_action_log WHERE id = ?', [$ids[0]]);
        $this->connection->executeStatement('UPDATE nowo_audit_seal SET pruned_by = 4 WHERE chain_seq = 1');
        $canonical = CanonicalForm::entry(4, 'checkpoint', [
            'at'           => '2026-01-01 00:00:00', 'reason' => 'forged', 'up_to' => 3,
            'pruned_count' => 1, 'pruned' => CanonicalForm::setDigest([1]), 'redacted_count' => 0, 'redacted' => CanonicalForm::setDigest([]),
        ]);
        $this->connection->insert('nowo_audit_seal', [
            'chain_seq' => 4, 'kind' => 'checkpoint', 'prev_hash' => $head->hash, 'row_hash' => CanonicalForm::rowHash($head->hash, $canonical),
            'algo'      => 'v1', 'sealed_at' => '2026-01-01 00:00:00', 'entry_reason' => 'forged', 'entry_up_to' => 3,
            'signature' => base64_encode('forged'),
        ]);

        self::assertEquals(new BrokenLink(4, null, BreakReason::EntrySignature), $this->verifier()->verify(1)->firstBroken);
    }

    public function testSignedCheckpointAndRedactionEntriesVerify(): void
    {
        $this->boot(['signing' => ['algorithm' => 'hmac-sha256', 'key' => self::KEY]]);
        $ids = $this->log(3, $this->user('alice'));
        $this->sealer()->seal();

        $this->checkpoints()->checkpoint('retention_purge', null, fn (): int => (int) $this->connection->executeStatement('DELETE FROM kernel_action_log WHERE id = ?', [$ids[0]]));
        $this->connection->executeStatement('UPDATE kernel_action_log SET ip_address = NULL WHERE id = ?', [$ids[1]]);
        self::assertSame(1, $this->redactor()->redact([$ids[1]]));

        self::assertEquals(['row' => 3, 'checkpoint' => 1, 'redaction' => 1], $this->kindCounts());
        self::assertNotNull($this->connection->fetchOne("SELECT signature FROM nowo_audit_seal WHERE kind = 'redaction'"));
        self::assertTrue($this->verifier()->verify(1)->ok);
    }

    public function testMovingAPruneMarkToAnotherRowBreaksTheCheckpointEntry(): void
    {
        $this->boot();
        $ids = $this->log(3, $this->user('alice'));
        $this->sealer()->seal();
        $this->checkpoints()->checkpoint('retention_purge', null, fn (): int => (int) $this->connection->executeStatement('DELETE FROM kernel_action_log WHERE id = ?', [$ids[0]]));

        // Delete a kept row and reuse the genuine checkpoint entry for it.
        $this->connection->executeStatement('DELETE FROM kernel_action_log WHERE id = ?', [$ids[1]]);
        $this->connection->executeStatement('UPDATE nowo_audit_seal SET pruned_by = 4 WHERE chain_seq = 2');

        self::assertEquals(new BrokenLink(4, null, BreakReason::RowHashMismatch), $this->verifier()->verify(1)->firstBroken);
    }

    public function testAMarkPointingBeyondTheHeadIsNotAnExcuse(): void
    {
        $this->boot();
        $ids = $this->log(2, $this->user('alice'));
        $this->sealer()->seal();

        $this->connection->executeStatement('DELETE FROM kernel_action_log WHERE id = ?', [$ids[0]]);
        $this->connection->executeStatement('UPDATE nowo_audit_seal SET pruned_by = 99 WHERE chain_seq = 1');

        self::assertEquals(new BrokenLink(1, $ids[0], BreakReason::RowMissing), $this->verifier()->verify(1)->firstBroken);
    }

    public function testRowsMissingBeforeACheckpointStayUnexcusedUntilAcknowledged(): void
    {
        $this->boot();
        $ids = $this->log(3, $this->user('alice'));
        $this->sealer()->seal();

        // Deleted by hand earlier: the nightly purge must not launder it.
        $this->connection->executeStatement('DELETE FROM kernel_action_log WHERE id = ?', [$ids[0]]);
        $checkpoint = $this->checkpoints()->checkpoint('retention_purge', null, fn (): int => (int) $this->connection->executeStatement('DELETE FROM kernel_action_log WHERE id = ?', [$ids[2]]));
        self::assertSame(1, $checkpoint?->prunedCount);
        self::assertEquals(new BrokenLink(1, $ids[0], BreakReason::RowMissing), $this->verifier()->verify(1)->firstBroken);

        // A delete that removed no sealed row writes nothing.
        self::assertNull($this->checkpoints()->checkpoint('retention_purge', null, static fn (): int => 0));

        // An explicit checkpoint without a delete records the missing row (actor and reason are in the entry).
        $acknowledged = $this->checkpoints()->checkpoint('acknowledge_manual_delete', 'admin-7');
        self::assertSame(1, $acknowledged?->prunedCount);
        self::assertSame('admin-7', $acknowledged->actor);
        self::assertTrue($this->verifier()->verify(1)->ok);
    }

    public function testALockLostDuringTheDeleteRecordsNothing(): void
    {
        $this->boot();
        $ids = $this->log(2, $this->user('alice'));
        $this->sealer()->seal();

        $held = [];
        try {
            $this->checkpoints()->checkpoint('retention_purge', null, function () use ($ids, &$held): int {
                // The TTL lapses and another process takes the lock.
                $held[] = $this->stealSealLock();

                return (int) $this->connection->executeStatement('DELETE FROM kernel_action_log WHERE id = ?', [$ids[0]]);
            });
            self::fail('A lost lock must stop the checkpoint.');
        } catch (SealLockedException $lost) {
            self::assertSame('CONFLICT_002', $lost->conflictCode());
            self::assertSame(DbalAuditCheckpointWriter::LOCK_LOST, $lost->getMessage());
        }

        self::assertNull($this->reader()->latestCheckpoint());
    }

    public function testFlippingRedactedAtToEditPersonalFieldsIsNamed(): void
    {
        $this->boot();
        $ids = $this->log(2, $this->user('alice'));
        $this->sealer()->seal();

        $this->connection->executeStatement("UPDATE nowo_audit_seal SET redacted_at = '2026-01-01 00:00:00', row_salt = NULL WHERE action_log_id = ?", [$ids[0]]);
        $this->connection->executeStatement("UPDATE kernel_action_log SET ip_address = '6.6.6.6' WHERE id = ?", [$ids[0]]);

        self::assertEquals(new BrokenLink(1, $ids[0], BreakReason::RedactionUnrecorded), $this->verifier()->verify(1)->firstBroken);
    }

    public function testARedactedRowThatKeepsItsSaltIsNamed(): void
    {
        $this->boot();
        $ids = $this->log(2, $this->user('alice'));
        $this->sealer()->seal();
        $this->redactor()->redact([$ids[0]]);

        $this->connection->executeStatement("UPDATE nowo_audit_seal SET row_salt = '" . str_repeat('ab', 32) . "' WHERE action_log_id = ?", [$ids[0]]);

        self::assertEquals(new BrokenLink(1, $ids[0], BreakReason::RedactionUnrecorded), $this->verifier()->verify(1)->firstBroken);
    }

    public function testReusingARedactionEntryForAnotherRowBreaksIt(): void
    {
        $this->boot();
        $ids = $this->log(2, $this->user('alice'));
        $this->sealer()->seal();
        $this->redactor()->redact([$ids[0]]);

        $this->connection->executeStatement("UPDATE nowo_audit_seal SET redacted_at = '2026-01-01 00:00:00', row_salt = NULL, redacted_by = 3 WHERE action_log_id = ?", [$ids[1]]);

        self::assertEquals(new BrokenLink(3, null, BreakReason::RowHashMismatch), $this->verifier()->verify(1)->firstBroken);
    }

    public function testAnUnknownEntryKindOrAnEntryWithALogIdIsNamed(): void
    {
        $this->boot();
        $this->log(2, $this->user('alice'));
        $this->sealer()->seal();

        $this->connection->executeStatement("UPDATE nowo_audit_seal SET kind = 'weird' WHERE chain_seq = 2");
        self::assertEquals(new BrokenLink(2, null, BreakReason::RowHashMismatch), $this->verifier()->verify(1)->firstBroken);

        $this->connection->executeStatement("UPDATE nowo_audit_seal SET kind = 'row', action_log_id = NULL WHERE chain_seq = 2");
        self::assertEquals(new BrokenLink(2, null, BreakReason::RowHashMismatch), $this->verifier()->verify(1)->firstBroken);
    }

    public function testAPruneMarkPointingAtARowEntryIsNotAnExcuse(): void
    {
        $this->boot(['signing' => ['algorithm' => 'hmac-sha256', 'key' => self::KEY]]);
        $ids = $this->log(3, $this->user('alice'));
        $this->sealer()->seal();

        $this->connection->executeStatement('DELETE FROM kernel_action_log WHERE id = ?', [$ids[0]]);
        $this->connection->executeStatement('UPDATE nowo_audit_seal SET pruned_by = 3 WHERE chain_seq = 1');

        self::assertEquals(new BrokenLink(1, $ids[0], BreakReason::RowMissing), $this->verifier()->verify(1)->firstBroken);
    }

    public function testARedactionMarkPointingAtARowEntryIsNotAnExcuse(): void
    {
        $this->boot(['signing' => ['algorithm' => 'hmac-sha256', 'key' => self::KEY]]);
        $ids = $this->log(3, $this->user('alice'));
        $this->sealer()->seal();
        $anchor = $this->anchor()->anchor();

        $this->connection->executeStatement("UPDATE kernel_action_log SET ip_address = '6.6.6.6' WHERE id = ?", [$ids[0]]);
        $this->connection->executeStatement("UPDATE nowo_audit_seal SET redacted_at = '2026-01-01 00:00:00', row_salt = NULL, redacted_by = 3 WHERE chain_seq = 1");

        self::assertEquals(new BrokenLink(1, $ids[0], BreakReason::RedactionUnrecorded), $this->verifier()->verify(1)->firstBroken);
        self::assertTrue($this->verifier()->verifyAnchor($anchor)->ok, 'The anchor alone cannot see it: verify must.');
    }

    public function testMarksPointingAtAnEntryOfTheWrongKindAreNotExcuses(): void
    {
        $this->boot(['signing' => ['algorithm' => 'hmac-sha256', 'key' => self::KEY]]);
        $ids = $this->log(4, $this->user('alice'));
        $this->sealer()->seal();
        $this->checkpoints()->checkpoint('retention_purge', null, fn (): int => (int) $this->connection->executeStatement('DELETE FROM kernel_action_log WHERE id = ?', [$ids[3]]));
        $this->connection->executeStatement('UPDATE kernel_action_log SET ip_address = NULL WHERE id = ?', [$ids[2]]);
        $this->redactor()->redact([$ids[2]]);
        self::assertTrue($this->verifier()->verify(1)->ok);

        // redacted_by at the checkpoint entry (5)
        $this->connection->executeStatement("UPDATE kernel_action_log SET ip_address = '6.6.6.6' WHERE id = ?", [$ids[0]]);
        $this->connection->executeStatement("UPDATE nowo_audit_seal SET redacted_at = '2026-01-01 00:00:00', row_salt = NULL, redacted_by = 5 WHERE chain_seq = 1");
        self::assertEquals(new BrokenLink(1, $ids[0], BreakReason::RedactionUnrecorded), $this->verifier()->verify(1)->firstBroken);

        // pruned_by at the redaction entry (6)
        $this->connection->executeStatement('DELETE FROM kernel_action_log WHERE id = ?', [$ids[1]]);
        $this->connection->executeStatement('UPDATE nowo_audit_seal SET pruned_by = 6 WHERE chain_seq = 2');
        self::assertEquals(new BrokenLink(2, $ids[1], BreakReason::RowMissing), $this->verifier()->verify(2)->firstBroken);
    }

    public function testALimitedRunNeverTrustsAnEntryItDidNotCheck(): void
    {
        $this->boot();
        $ids = $this->log(3, $this->user('alice'));
        $this->sealer()->seal();
        $this->checkpoints()->checkpoint('retention_purge', null, fn (): int => (int) $this->connection->executeStatement('DELETE FROM kernel_action_log WHERE id = ?', [$ids[0]]));

        self::assertEquals(new BrokenLink(1, $ids[0], BreakReason::RowMissing), $this->verifier()->verify(1, 2)->firstBroken);
        self::assertTrue($this->verifier()->verify(1, 4)->ok);
    }

    public function testAKeepAliveAfterTheLockWasLostFailsWithConflict(): void
    {
        $this->boot();
        $ids  = $this->log(1, $this->user('alice'));
        $held = [];
        $this->sealer()->seal();

        try {
            $this->checkpoints()->checkpoint('retention_purge', null, function (callable $keepAlive) use ($ids, &$held): int {
                $held[] = $this->stealSealLock();
                $keepAlive();

                return (int) $this->connection->executeStatement('DELETE FROM kernel_action_log WHERE id = ?', [$ids[0]]);
            });
            self::fail('A keep-alive on a lost lock must fail.');
        } catch (SealLockedException $lost) {
            self::assertSame('CONFLICT_002', $lost->conflictCode());
        }

        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM kernel_action_log'));
    }

    public function testAKeepAliveRefreshConflictIsALockConflict(): void
    {
        $lock = $this->createMock(LockInterface::class);
        $lock->method('isAcquired')->willReturn(true);
        $lock->method('isExpired')->willReturn(false);
        $lock->method('refresh')->willThrowException(new LockConflictedException());
        $writer = (new ReflectionClass(DbalAuditCheckpointWriter::class))->newInstanceWithoutConstructor();

        try {
            (new ReflectionMethod(DbalAuditCheckpointWriter::class, 'ensureHeld'))->invoke($writer, $lock);
            self::fail('A refresh conflict must become a seal conflict.');
        } catch (SealLockedException $lost) {
            self::assertSame('CONFLICT_002', $lost->conflictCode());
            self::assertInstanceOf(LockConflictedException::class, $lost->getPrevious());
        }
    }

    public function testAFutureDatedAnchorRowIsIgnored(): void
    {
        $this->boot();
        $this->log(2, $this->user('alice'));
        $this->sealer()->seal();
        $this->connection->insert('nowo_audit_anchor', [
            'head_seq' => 1, 'head_hash' => str_repeat('f', 64), 'row_count' => 1, 'checkpoint_count' => 0, 'redaction_count' => 0,
            'algo'     => 'v1', 'created_at' => '2099-01-01 00:00:00',
        ]);

        $anchor = $this->anchor()->anchor();
        self::assertSame(2, $anchor->headSeq);
        self::assertSame($this->reader()->head()->hash, $anchor->headHash);
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM nowo_audit_anchor'));

        // A stored anchor of today that describes another head is not reused either.
        $this->log(1, $this->user('bob'));
        $this->sealer()->seal();
        self::assertSame(3, $this->anchor()->anchor()->headSeq);
        self::assertSame(3, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM nowo_audit_anchor'));
    }

    public function testAStoredAnchorWithAForgedSignatureIsNotReused(): void
    {
        $this->boot(['signing' => ['algorithm' => 'hmac-sha256', 'key' => self::KEY]]);
        $this->log(1, $this->user('alice'));
        $this->sealer()->seal();
        $first = $this->anchor()->anchor();

        $this->connection->executeStatement("UPDATE nowo_audit_anchor SET signature = 'Zm9yZ2Vk'");
        $second = $this->anchor()->anchor();

        self::assertNotSame('Zm9yZ2Vk', $second->signature);
        self::assertSame($first->headHash, $second->headHash);
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM nowo_audit_anchor'));
        self::assertEquals($second, $this->anchor()->anchor());
    }

    public function testAnUnsignedStoredAnchorIsNotReusedOnceAKeyIsConfigured(): void
    {
        $this->boot(['signing' => ['algorithm' => 'hmac-sha256', 'key' => self::KEY, 'key_id' => 'k']]);
        $this->log(1, $this->user('alice'));
        $this->sealer()->seal();
        $head = $this->reader()->head();
        $this->connection->insert('nowo_audit_anchor', [
            'head_seq' => 1, 'head_hash' => $head->hash, 'row_count' => 1, 'checkpoint_count' => 0, 'redaction_count' => 0,
            'algo'     => 'v1', 'created_at' => $this->connection->fetchOne('SELECT sealed_at FROM nowo_audit_seal'), 'key_id' => 'k',
        ]);

        self::assertNotNull($this->anchor()->anchor()->signature);
    }

    public function testVerifyAnchorDetectsTruncationReSealingAndForgery(): void
    {
        $this->boot(['signing' => ['algorithm' => 'hmac-sha256', 'key' => self::KEY]]);
        $ids = $this->log(4, $this->user('alice'));
        $this->sealer()->seal();
        $this->checkpoints()->checkpoint('retention_purge', null, fn (): int => (int) $this->connection->executeStatement('DELETE FROM kernel_action_log WHERE id = ?', [$ids[0]]));
        $anchor = $this->anchor()->anchor();
        self::assertSame(1, $anchor->checkpointCount);
        self::assertSame(4, $anchor->rowCount);

        self::assertTrue($this->verifier()->verifyAnchor($anchor)->ok);
        self::assertTrue($this->verifier()->verifyAnchor(ChainAnchor::fromArray($anchor->toArray()))->ok);

        $forged = new ChainAnchor($anchor->algo, $anchor->headSeq, $anchor->headHash, $anchor->rowCount + 1, $anchor->createdAt, $anchor->signature, $anchor->keyId, $anchor->signatureAlgorithm, 1, 0);
        self::assertSame(BreakReason::AnchorSignature, $this->verifier()->verifyAnchor($forged)->firstBroken?->reason);
        $unsigned = new ChainAnchor($anchor->algo, $anchor->headSeq, $anchor->headHash, $anchor->rowCount, $anchor->createdAt);
        self::assertSame(BreakReason::AnchorSignature, $this->verifier()->verifyAnchor($unsigned)->firstBroken?->reason);

        // The tail is deleted and the last row sealed again: another salt, another hash.
        $this->connection->executeStatement('DELETE FROM nowo_audit_seal WHERE chain_seq >= 4');
        $this->sealer()->seal();
        $resealed = $this->verifier()->verifyAnchor($anchor);
        self::assertFalse($resealed->ok);
        self::assertEquals(new BrokenLink(5, null, BreakReason::HeadRegressed), $resealed->firstBroken);
        self::assertTrue($this->verifier()->verify(2)->ok, 'Without the anchor the rewritten tail looks consistent.');

        $this->log(1, $this->user('bob'));
        $this->sealer()->seal();
        self::assertSame(BreakReason::AnchorMismatch, $this->verifier()->verifyAnchor($anchor)->firstBroken?->reason);
    }

    public function testVerifyAnchorWithoutKeyChecksHashAndCounts(): void
    {
        $this->boot();
        $this->log(2, $this->user('alice'));
        $this->sealer()->seal();
        $anchor = $this->anchor()->anchor();

        self::assertTrue($this->verifier()->verifyAnchor($anchor)->ok);
        $wrongCounts = new ChainAnchor('v1', 2, $anchor->headHash, 2, $anchor->createdAt, null, null, null, 1, 0);
        self::assertSame(BreakReason::AnchorMismatch, $this->verifier()->verifyAnchor($wrongCounts)->firstBroken?->reason);
        $signed = new ChainAnchor('v1', 2, $anchor->headHash, 2, $anchor->createdAt, 'c2ln');
        self::assertSame(BreakReason::AnchorSignature, $this->verifier()->verifyAnchor($signed)->firstBroken?->reason);
        $genesis = new ChainAnchor('v1', 0, SealAlgorithm::GENESIS_HASH, 0, $anchor->createdAt);
        self::assertTrue($this->verifier()->verifyAnchor($genesis)->ok);
        self::assertSame(BreakReason::HeadRegressed, $this->verifier()->verifyAnchor(new ChainAnchor('v1', 9, 'x', 9, $anchor->createdAt))->firstBroken?->reason);
    }

    public function testTheVerifyCommandChecksAnAnchorFile(): void
    {
        $this->boot();
        $this->log(2, $this->user('alice'));
        $this->sealer()->seal();
        $anchor = $this->anchor()->anchor();
        $file   = (string) tempnam(sys_get_temp_dir(), 'anchor');
        $tester = new CommandTester($this->application()->find(VerifyAuditChainCommand::NAME));

        try {
            file_put_contents($file, (string) json_encode($anchor->toArray()));
            self::assertSame(0, $tester->execute(['--anchor' => $file]));
            self::assertStringContainsString('matches', $tester->getDisplay());

            file_put_contents($file, (string) json_encode(['headHash' => 'x'] + $anchor->toArray()));
            self::assertSame(1, $tester->execute(['--anchor' => $file]));
            self::assertStringContainsString('anchor_mismatch', $tester->getDisplay());

            file_put_contents($file, '{"algo": 1}');
            self::assertSame(2, $tester->execute(['--anchor' => $file]));
            file_put_contents($file, 'not json');
            self::assertSame(2, $tester->execute(['--anchor' => $file]));
            self::assertSame(2, $tester->execute(['--anchor' => $file . '.missing']));
        } finally {
            unlink($file);
        }
    }

    public function testARowBelowTheLookBackWindowLeftUnsealedIsNamed(): void
    {
        $this->boot(['lookback_ids' => 1]);
        $this->log(5, $this->user('alice'));
        $this->sealer()->seal();

        $this->connection->executeStatement("INSERT INTO kernel_action_log (id, action, context, created_at) VALUES (-5, 'backdated', '[]', '" . date('Y-m-d H:i:s') . "')");
        self::assertSame(0, $this->sealer()->seal()->sealed);

        self::assertEquals(new BrokenLink(0, -5, BreakReason::UnsealedRow), $this->verifier()->verify()->firstBroken);
        self::assertTrue($this->verifier()->verify(1, 5)->ok, 'A limited run does not look for unsealed rows.');
    }

    public function testAnOldRowThatWasNeverSealedIsNamedAndAFreshOneIsNot(): void
    {
        $this->boot();
        $ids = $this->log(2, $this->user('alice'));
        self::assertTrue($this->verifier()->verify()->ok, 'Fresh unsealed rows are within the grace period.');

        $this->connection->executeStatement("UPDATE kernel_action_log SET created_at = '2000-01-01 00:00:00' WHERE id = ?", [$ids[1]]);
        self::assertEquals(new BrokenLink(0, $ids[1], BreakReason::UnsealedRow), $this->verifier()->verify()->firstBroken);

        $this->sealer()->seal();
        self::assertTrue($this->verifier()->verify()->ok);
    }

    public function testAFutureDatedRowIsSealedAtOnce(): void
    {
        $this->boot(['settle_seconds' => 600]);
        $ids = $this->log(2, $this->user('alice'));
        $this->connection->executeStatement("UPDATE kernel_action_log SET created_at = '2099-01-01 00:00:00' WHERE id = ?", [$ids[1]]);

        self::assertSame(1, $this->sealer()->seal()->sealed);
        self::assertNotNull($this->reader()->sealOf($ids[1]));
        self::assertNull($this->reader()->sealOf($ids[0]));
        self::assertTrue($this->verifier()->verify()->ok);
    }

    public function testShippedDefaultsTheEntityDoesNotMapAreSkipped(): void
    {
        // The kernel log extends AbstractActionLog: it maps actor / subject, not actorId / subjectId.
        $this->boot();
        $this->log(2, $this->user('alice'));
        self::assertSame(2, $this->sealer()->seal()->sealed);

        $store = $this->kernel->getContainer()->get('test.seal_store');
        self::assertInstanceOf(SealStore::class, $store);
        $names = array_map(static fn (SealedField $field): string => $field->name, $store->table()->fields);
        self::assertContains('actor', $names);
        self::assertNotContains('actorId', $names);
        self::assertNotContains('subjectId', $names);
        self::assertTrue($this->verifier()->verify(1)->ok);

        // A shipped default listed explicitly is skipped too; only other names fail.
        $this->kernel->shutdown();
        $this->boot(['fields' => ['personal' => ['actor', 'actorId', 'ipAddress']]]);
        $this->log(1, $this->user('bob'));
        self::assertSame(1, $this->sealer()->seal()->sealed);
    }

    public function testAMisspeltFieldNameFailsAtFirstUse(): void
    {
        $this->boot(['fields' => ['plain' => ['action', 'ip_address']]]);
        $this->log(1, $this->user('alice'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"ip_address"');
        $this->sealer()->seal();
    }

    public function testBigJsonNumbersStayDistinct(): void
    {
        $this->boot();
        $alice = $this->user('alice');
        $row   = (new KernelActionLog())->setAction('pay')->setActor($alice);
        $this->em->persist($row);
        $this->em->flush();
        $this->connection->executeStatement("UPDATE kernel_action_log SET context = '{\"amount\":12345678901234567890}' WHERE id = ?", [$row->getId()]);
        $this->sealer()->seal();

        $this->connection->executeStatement("UPDATE kernel_action_log SET context = '{\"amount\":12345678901234567891}' WHERE id = ?", [$row->getId()]);

        self::assertSame(BreakReason::PiiDigestMismatch, $this->verifier()->verify(1)->firstBroken?->reason);
    }

    /**
     * @return array<string, int>
     */
    private function kindCounts(): array
    {
        $counts = [];
        foreach ($this->connection->fetchAllAssociative('SELECT kind, COUNT(*) AS n FROM nowo_audit_seal GROUP BY kind ORDER BY kind DESC') as $row) {
            $counts[(string) $row['kind']] = (int) $row['n'];
        }

        return $counts;
    }

    /** The seal lock's TTL lapses and another process takes it (the returned lock must be kept referenced). */
    private function stealSealLock(): LockInterface
    {
        $factory = $this->kernel->getContainer()->get('test.seal_lock_factory');
        self::assertInstanceOf(LockFactory::class, $factory);
        $inMemory = (new ReflectionProperty(LockFactory::class, 'store'))->getValue($factory);
        self::assertInstanceOf(InMemoryStore::class, $inMemory);
        foreach (['locks', 'readLocks'] as $property) {
            (new ReflectionProperty(InMemoryStore::class, $property))->setValue($inMemory, []);
        }
        $other = $factory->createLock('nowo_audit_kit.seal.nowo_audit_');
        self::assertTrue($other->acquire());

        return $other;
    }
}

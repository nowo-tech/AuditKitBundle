<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Tests\Integration\Seal;

use ArrayObject;
use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\AuditKitBundle\ActionLog\Command\PurgeActionLogCommand;
use Nowo\AuditKitBundle\DependencyInjection\NowoAuditKitExtension;
use Nowo\AuditKitBundle\Seal\AuditChainAnchorInterface;
use Nowo\AuditKitBundle\Seal\AuditChainReaderInterface;
use Nowo\AuditKitBundle\Seal\AuditChainVerifierInterface;
use Nowo\AuditKitBundle\Seal\AuditCheckpointWriterInterface;
use Nowo\AuditKitBundle\Seal\AuditRedactorInterface;
use Nowo\AuditKitBundle\Seal\AuditSealerInterface;
use Nowo\AuditKitBundle\Seal\ChainAnchor;
use Nowo\AuditKitBundle\Seal\Command\AnchorAuditChainCommand;
use Nowo\AuditKitBundle\Seal\Command\SealAuditChainCommand;
use Nowo\AuditKitBundle\Seal\Command\VerifyAuditChainCommand;
use Nowo\AuditKitBundle\Seal\Messenger\SealAuditChainMessage;
use Nowo\AuditKitBundle\Seal\SealActivation;
use Nowo\AuditKitBundle\Seal\SealAlgorithm;
use Nowo\AuditKitBundle\Seal\SealLockedException;
use Nowo\AuditKitBundle\Seal\SealNotReadyException;
use Nowo\AuditKitBundle\Seal\SealRunResult;
use Nowo\AuditKitBundle\Seal\SwitchableAuditChain;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

use function file_put_contents;
use function getenv;
use function json_decode;
use function json_encode;
use function str_repeat;
use function sys_get_temp_dir;
use function unlink;

/**
 * Since 2.4.0: the runtime switch `sealing.active` (env-capable) and the production guard of an unsigned chain.
 */
final class SealRuntimeSwitchTest extends SealKernelTestCase
{
    private const ENV = 'AUDIT_SEAL_ACTIVE_TEST';

    protected function tearDown(): void
    {
        unset($_SERVER[self::ENV], $_SERVER['AUDIT_SEAL_ACTIVE']);
        parent::tearDown();
    }

    public function testInactiveFromAnEnvVarIsANoOpChain(): void
    {
        $_SERVER[self::ENV] = '0';
        $this->boot(['active' => '%env(bool:' . self::ENV . ')%']);
        $ids = $this->log(3, $this->user('alice'));

        self::assertInstanceOf(SwitchableAuditChain::class, $this->sealer());
        $run = $this->sealer()->seal();
        self::assertSame(0, $run->sealed);
        self::assertSame(0, $run->headSeq);
        self::assertSame(SealAlgorithm::GENESIS_HASH, $run->headHash);
        self::assertSame(0, $this->sealCount());

        self::assertFalse($this->reader()->enabled());
        self::assertSame(0, $this->reader()->head()->chainSeq);
        self::assertSame(0, $this->reader()->unsealedCount());
        self::assertNull($this->reader()->sealOf($ids[0]));
        self::assertNull($this->reader()->latestCheckpoint());
        self::assertSame([], $this->reader()->checkpoints());
        self::assertNull($this->reader()->latestAnchor());

        $verified = $this->verifier()->verify(1);
        self::assertTrue($verified->ok);
        self::assertSame(0, $verified->rowsChecked);
        self::assertTrue($this->verifier()->verifyAnchor(new ChainAnchor(SealAlgorithm::V1, 5, str_repeat('a', 64), 5, new DateTimeImmutable()))->ok);

        $anchor = $this->anchor()->anchor(true);
        self::assertSame(0, $anchor->headSeq);
        self::assertNull($anchor->signature);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM nowo_audit_anchor'));

        // The command and the message go through the same port.
        $tester = new CommandTester($this->application()->find(SealAuditChainCommand::NAME));
        self::assertSame(0, $tester->execute([]));
        $bus = $this->kernel->getContainer()->get('test.seal.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $sealed = $bus->dispatch(new SealAuditChainMessage())->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(SealRunResult::class, $sealed);
        self::assertSame(0, $sealed->sealed);
        self::assertSame(0, $this->sealCount());
    }

    /** ZES-AK-L1: verify, verify --anchor and anchor warn and exit 3 while inactive, so monitoring does not go green. */
    public function testIntegrityCommandsWarnAndExitThreeWhileInactive(): void
    {
        $_SERVER[self::ENV] = '0';
        $this->boot(['active' => '%env(bool:' . self::ENV . ')%']);
        $this->log(2, $this->user('alice'));

        $verify = new CommandTester($this->application()->find(VerifyAuditChainCommand::NAME));
        self::assertSame(VerifyAuditChainCommand::INACTIVE, $verify->execute(['--from' => '1']));
        self::assertStringContainsString('Sealing is inactive', $verify->getDisplay());
        self::assertStringNotContainsString('verified (chain_seq', $verify->getDisplay());
        self::assertSame(0, $verify->execute(['--from' => '1', '--allow-inactive' => true]));
        self::assertStringContainsString('Sealing is inactive', $verify->getDisplay());

        $file = sys_get_temp_dir() . '/nowo-audit-kit-inactive-anchor.json';
        file_put_contents($file, (string) json_encode((new ChainAnchor(SealAlgorithm::V1, 5, str_repeat('a', 64), 5, new DateTimeImmutable()))->toArray()));
        try {
            self::assertSame(VerifyAuditChainCommand::INACTIVE, $verify->execute(['--anchor' => $file]));
            self::assertStringContainsString('Sealing is inactive', $verify->getDisplay());
            self::assertStringNotContainsString('matches the chain', $verify->getDisplay());
            self::assertSame(0, $verify->execute(['--anchor' => $file, '--allow-inactive' => true]));
        } finally {
            unlink($file);
        }

        $anchor = new CommandTester($this->application()->find(AnchorAuditChainCommand::NAME));
        self::assertSame(AnchorAuditChainCommand::INACTIVE, $anchor->execute([], ['capture_stderr_separately' => true]));
        self::assertSame('', $anchor->getDisplay(), 'No meaningless anchor on stdout.');
        self::assertStringContainsString('Sealing is inactive', $anchor->getErrorOutput());
        self::assertSame(0, $anchor->execute(['--allow-inactive' => true], ['capture_stderr_separately' => true]));
        // getDisplay(true): a different call than the empty one asserted above (PHPStan remembers that one).
        $printed = json_decode($anchor->getDisplay(true), true);
        self::assertIsArray($printed);
        self::assertSame(0, $printed['headSeq'] ?? null);
        self::assertStringContainsString('Sealing is inactive', $anchor->getErrorOutput());
        // Without a separate error output the warning goes to the only output.
        self::assertSame(AnchorAuditChainCommand::INACTIVE, $anchor->execute([]));
        self::assertStringContainsString('Sealing is inactive', $anchor->getDisplay());
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM nowo_audit_anchor'));
    }

    public function testIntegrityCommandsSucceedWhileActive(): void
    {
        $this->boot();
        $this->log(1, $this->user('alice'));
        $this->sealer()->seal();

        $verify = new CommandTester($this->application()->find(VerifyAuditChainCommand::NAME));
        self::assertSame(0, $verify->execute(['--from' => '1']));
        self::assertStringNotContainsString('Sealing is inactive', $verify->getDisplay());
        $anchor = new CommandTester($this->application()->find(AnchorAuditChainCommand::NAME));
        self::assertSame(0, $anchor->execute([]));
        $printed = json_decode($anchor->getDisplay(), true);
        self::assertIsArray($printed);
        self::assertSame(1, $printed['headSeq'] ?? null);
    }

    /** ZES-AK-I1: the documented variable has a default ("true"), so leaving it unset does not break the ports. */
    public function testTheDocumentedVariableDefaultsToActive(): void
    {
        unset($_SERVER['AUDIT_SEAL_ACTIVE']);
        self::assertFalse(getenv('AUDIT_SEAL_ACTIVE'));
        $this->boot(['active' => '%env(bool:AUDIT_SEAL_ACTIVE)%']);
        self::assertTrue($this->reader()->enabled());
        self::assertSame('true', $this->kernel->getContainer()->getParameter(NowoAuditKitExtension::SEAL_ACTIVE_ENV_DEFAULT));
        $this->kernel->shutdown();

        $_SERVER['AUDIT_SEAL_ACTIVE'] = 'false';
        $this->boot(['active' => '%env(bool:AUDIT_SEAL_ACTIVE)%']);
        self::assertFalse($this->reader()->enabled());
    }

    /** ZES-v-I3: a host that defines `env(AUDIT_SEAL_ACTIVE)` wins over the bundle default ("true"). */
    public function testAHostDefinedEnvDefaultOverridesTheBundleDefault(): void
    {
        unset($_SERVER['AUDIT_SEAL_ACTIVE']);
        self::assertFalse(getenv('AUDIT_SEAL_ACTIVE'));
        $this->boot(['active' => '%env(bool:AUDIT_SEAL_ACTIVE)%'], false, [NowoAuditKitExtension::SEAL_ACTIVE_ENV_DEFAULT => 'false']);

        self::assertSame('false', $this->kernel->getContainer()->getParameter(NowoAuditKitExtension::SEAL_ACTIVE_ENV_DEFAULT));
        self::assertFalse($this->reader()->enabled());
        $this->kernel->shutdown();

        // A real environment variable still beats both defaults.
        $_SERVER['AUDIT_SEAL_ACTIVE'] = 'true';
        $this->boot(['active' => '%env(bool:AUDIT_SEAL_ACTIVE)%'], false, [NowoAuditKitExtension::SEAL_ACTIVE_ENV_DEFAULT => 'false']);
        self::assertTrue($this->reader()->enabled());
    }

    public function testActiveFromAnEnvVar(): void
    {
        $_SERVER[self::ENV] = 'true';
        $this->boot(['active' => '%env(bool:' . self::ENV . ')%']);
        $this->log(2, $this->user('alice'));

        self::assertTrue($this->reader()->enabled());
        self::assertSame(2, $this->sealer()->seal()->sealed);
        self::assertTrue($this->verifier()->verify(1)->ok);
    }

    public function testPurgeWhileInactiveOnANeverSealedChainWritesNothing(): void
    {
        $_SERVER[self::ENV] = '0';
        $this->boot(['active' => '%env(bool:' . self::ENV . ')%']);
        $old = $this->log(2, $this->user('alice'), 'page.viewed');
        $this->connection->executeStatement("UPDATE kernel_action_log SET created_at = '2000-01-01 00:00:00' WHERE id IN (?, ?)", $old);

        $tester = new CommandTester($this->application()->find(PurgeActionLogCommand::NAME));
        self::assertSame(0, $tester->execute(['--action' => ['page.viewed']]));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM kernel_action_log'));
        self::assertSame(0, $this->sealCount());
    }

    /** ZES-AK-L2: the nightly purge while inactive records the sealed rows it removed, like redaction does. */
    public function testPurgeWhileInactiveRecordsTheSealedRowsItRemoved(): void
    {
        $_SERVER[self::ENV] = '0';
        $this->boot(['active' => '%env(bool:' . self::ENV . ')%']);
        $old = $this->log(3, $this->user('alice'), 'page.viewed');
        self::assertSame(3, $this->dbalSealer()->seal()->sealed);
        $this->connection->executeStatement("UPDATE kernel_action_log SET created_at = '2000-01-01 00:00:00' WHERE id IN (?, ?)", [$old[0], $old[1]]);

        $tester = new CommandTester($this->application()->find(PurgeActionLogCommand::NAME));
        self::assertSame(0, $tester->execute(['--action' => ['page.viewed']]));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM kernel_action_log'));
        self::assertSame(['row', 'row', 'row', 'checkpoint'], $this->kinds());
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM nowo_audit_seal WHERE pruned_by = 4'));
        self::assertSame(PurgeActionLogCommand::CHECKPOINT_REASON, $this->connection->fetchOne('SELECT entry_reason FROM nowo_audit_seal WHERE chain_seq = 4'));
    }

    /**
     * Redaction while inactive still marks the sealed rows and appends its signed entry, so the chain verifies once it
     * is active again; rows written while inactive are sealed by the first run after re-activation.
     */
    public function testRedactionWhileInactiveKeepsTheChainVerifiable(): void
    {
        $this->boot();
        $alice = $this->user('alice');
        $ids   = $this->log(3, $alice);
        self::assertSame(3, $this->sealer()->seal()->sealed);

        $inactive = $this->inactiveChain();
        $this->connection->executeStatement("UPDATE kernel_action_log SET ip_address = NULL, context = '[]' WHERE id = ?", [$ids[0]]);
        self::assertSame(1, $inactive->redact([$ids[0]]));
        // Deleting the user while inactive: redact its rows first, then the foreign key nulls actor_id.
        self::assertSame(2, $inactive->redactInvolving((int) $alice->id));
        $this->connection->executeStatement('UPDATE kernel_action_log SET actor_id = NULL WHERE id IN (?, ?)', [$ids[1], $ids[2]]);
        $later = $this->log(2, $this->user('bob'));
        self::assertSame(0, $inactive->seal()->sealed);
        self::assertSame(['row', 'row', 'row', 'redaction', 'redaction'], $this->kinds());

        // Active again: seal the rows written meanwhile, then the whole chain verifies.
        self::assertSame(2, $this->sealer()->seal()->sealed);
        self::assertTrue($this->verifier()->verify(1)->ok);
        self::assertNotNull($this->reader()->sealOf($ids[0])?->redactedAt);
        self::assertNotNull($this->reader()->sealOf($later[1]));
    }

    /**
     * ZES-AK-L2: a delete while inactive is recorded by a checkpoint naming exactly the sealed rows it removed, so the
     * chain verifies once active again without an acknowledging checkpoint.
     */
    public function testADeleteWhileInactiveIsRecorded(): void
    {
        $this->boot();
        $ids = $this->log(3, $this->user('alice'));
        $this->sealer()->seal();

        $deleted    = false;
        $checkpoint = $this->inactiveChain()->checkpoint('project_history_clear', 7, function (callable $keepAlive) use ($ids, &$deleted): int {
            $keepAlive();
            $deleted = true;

            return (int) $this->connection->executeStatement('DELETE FROM kernel_action_log WHERE id = ?', [$ids[1]]);
        });
        self::assertTrue($deleted);
        self::assertNotNull($checkpoint);
        self::assertSame(1, $checkpoint->prunedCount);
        self::assertSame('7', $checkpoint->actor);
        self::assertSame(['row', 'row', 'row', 'checkpoint'], $this->kinds());
        self::assertTrue($this->verifier()->verify(1)->ok);

        // Without a delete there is nothing to record while inactive (an acknowledgement belongs to an active chain).
        self::assertNull($this->inactiveChain()->checkpoint('noop'));
        self::assertSame(4, $this->sealCount());
    }

    /** ZES-AK-L2: an inactive delete takes the seal lock; a busy lock refuses it before the delete runs. */
    public function testADeleteWhileInactiveWaitsForTheSealLock(): void
    {
        $this->boot();
        $this->log(1, $this->user('alice'));
        $this->sealer()->seal();

        $lock    = $this->holdSealLock();
        $deleted = false;
        try {
            $this->inactiveChain()->checkpoint('x', null, static function () use (&$deleted): int {
                $deleted = true;

                return 0;
            });
            self::fail('SealLockedException expected');
        } catch (SealLockedException $locked) {
            self::assertFalse($locked->committed);
        } finally {
            $lock->release();
        }
        self::assertFalse($deleted);
    }

    /**
     * ZES-AK-L2, mixed fleet: web workers with `active` false and a cron with `active` true share the lock and the
     * chain. The inactive purge records the sealed row it removed, the active sealer seals what is left, and the chain
     * verifies without a repair.
     */
    public function testMixedActiveFleetKeepsTheChainVerifiable(): void
    {
        $this->boot();
        $alice  = $this->user('alice');
        $sealed = $this->log(3, $alice);
        self::assertSame(3, $this->sealer()->seal()->sealed);
        $fresh = $this->log(2, $alice);

        $web        = $this->inactiveChain();
        $checkpoint = $web->checkpoint('retention_purge', null, fn (): int => (int) $this->connection->executeStatement('DELETE FROM kernel_action_log WHERE id IN (?, ?)', [$sealed[1], $fresh[0]]));
        self::assertNotNull($checkpoint);
        self::assertSame(1, $checkpoint->prunedCount, 'Only the sealed row is named; the unsealed one needs nothing.');
        self::assertSame(1, $web->redact([$sealed[0]]));

        // The cron (active) seals the row left over and the whole chain verifies.
        self::assertSame(1, $this->sealer()->seal()->sealed);
        self::assertNotNull($this->reader()->sealOf($fresh[1]));
        self::assertNull($this->reader()->sealOf($fresh[0]));
        self::assertSame(['row', 'row', 'row', 'checkpoint', 'redaction', 'row'], $this->kinds());
        $verification = $this->verifier()->verify(1);
        self::assertTrue($verification->ok, (string) json_encode($verification->toArray()));
    }

    /** ZES-AK-L2 + M1: inactive, unsigned, production: a delete on an empty chain runs; one on a sealed chain is refused first. */
    public function testUnsignedInactiveChainGuardsADeleteOnlyWhenTheChainHasEntries(): void
    {
        $this->boot(['active' => false, 'signing' => ['allow_unsigned' => false]]);
        $ids = $this->log(2, $this->user('alice'));

        /** @var ArrayObject<int, bool> $deletes */
        $deletes = new ArrayObject();
        $delete  = function () use ($ids, $deletes): int {
            $deletes->append(true);

            return (int) $this->connection->executeStatement('DELETE FROM kernel_action_log WHERE id = ?', [$ids[0]]);
        };
        self::assertNull($this->checkpoints()->checkpoint('x', null, $delete));
        self::assertCount(1, $deletes);
        self::assertSame(0, $this->sealCount());

        self::assertSame(1, $this->dbalSealer()->seal()->sealed);
        try {
            $this->checkpoints()->checkpoint('x', null, $delete);
            self::fail('SealNotReadyException expected');
        } catch (SealNotReadyException $e) {
            self::assertSame(SealActivation::UNSIGNED_IN_PRODUCTION, $e->getMessage());
        }
        self::assertCount(1, $deletes, 'The host delete never runs before the guard.');
        self::assertSame(['row'], $this->kinds());
    }

    /** ZES-v-I2: inactive, unsigned, production: a chain whose sealed rows are all gone from the log does not hold a purge back. */
    public function testUnsignedInactiveChainAllowsADeleteThatCannotRemoveASealedRow(): void
    {
        $this->boot(['active' => false, 'signing' => ['allow_unsigned' => false]]);
        $sealed = $this->log(1, $this->user('alice'));
        self::assertSame(1, $this->dbalSealer()->seal()->sealed);
        // The sealed row leaves the log by another path (a host purge with the guard off, a manual delete).
        $this->connection->executeStatement('DELETE FROM kernel_action_log WHERE id = ?', [$sealed[0]]);
        $fresh = $this->log(2, $this->user('bob'));

        $delete = fn (): int => (int) $this->connection->executeStatement('DELETE FROM kernel_action_log WHERE id = ?', [$fresh[0]]);
        self::assertNull($this->checkpoints()->checkpoint('x', null, $delete), 'Nothing sealed was removed: no entry, no refusal.');
        self::assertSame(['row'], $this->kinds());
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM kernel_action_log'), 'The unsealed row went.');
    }

    /** ZES-v-I2: with a sealed row still in the log the same purge is refused before it runs (fails closed). */
    public function testUnsignedInactiveChainRefusesADeleteWhileASealedRowIsStillInTheLog(): void
    {
        $this->boot(['active' => false, 'signing' => ['allow_unsigned' => false]]);
        $alice = $this->user('alice');
        $this->log(1, $alice);
        self::assertSame(1, $this->dbalSealer()->seal()->sealed);
        $fresh = $this->log(1, $alice);

        /** @var ArrayObject<int, bool> $ran */
        $ran = new ArrayObject();
        try {
            $this->checkpoints()->checkpoint('x', null, function () use ($ran, $fresh): int {
                $ran->append(true);

                return (int) $this->connection->executeStatement('DELETE FROM kernel_action_log WHERE id = ?', [$fresh[0]]);
            });
            self::fail('SealNotReadyException expected');
        } catch (SealNotReadyException $e) {
            self::assertSame(SealActivation::UNSIGNED_IN_PRODUCTION, $e->getMessage());
        }
        self::assertCount(0, $ran, 'The host delete never runs.');
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM kernel_action_log'));
    }

    public function testEnabledFromAnEnvVarIsAContainerError(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"nowo_audit_kit.sealing.active');
        $this->boot(['enabled' => '%env(bool:' . self::ENV . ')%']);
    }

    public function testUnsignedActiveChainFailsInProduction(): void
    {
        $this->boot(['signing' => ['allow_unsigned' => false]]);
        $alice = $this->user('alice');
        $ids   = $this->log(2, $alice);
        // One row sealed by the unguarded DBAL sealer (as a 2.3.0 chain would have it), so redaction has a row to mark.
        self::assertSame(1, $this->dbalSealer()->seal(1)->sealed);

        /** @var ArrayObject<int, bool> $deletes */
        $deletes = new ArrayObject();
        foreach ([
            fn (): mixed => $this->sealer()->seal(),
            fn (): mixed => $this->verifier()->verify(),
            fn (): mixed => $this->verifier()->verifyAnchor(new ChainAnchor(SealAlgorithm::V1, 0, SealAlgorithm::GENESIS_HASH, 0, new DateTimeImmutable())),
            fn (): mixed => $this->anchor()->anchor(),
            fn (): mixed => $this->checkpoints()->checkpoint('x', null, static function () use ($deletes): int {
                $deletes->append(true);

                return 0;
            }),
            fn (): mixed => $this->redactor()->redact($ids),
            fn (): mixed => $this->redactor()->redactInvolving((int) $alice->id),
        ] as $call) {
            try {
                $call();
                self::fail('SealNotReadyException expected');
            } catch (SealNotReadyException $e) {
                self::assertSame(SealActivation::UNSIGNED_IN_PRODUCTION, $e->getMessage());
            }
        }

        self::assertCount(0, $deletes, 'The host delete never runs before the guard.');
        self::assertSame(['row'], $this->kinds(), 'A refused redaction rolls its marks back.');
        self::assertNull($this->reader()->sealOf($ids[0])?->redactedAt);
        // The read side stays usable (an integrity page must not crash).
        self::assertTrue($this->reader()->enabled());
        self::assertSame(1, $this->reader()->unsealedCount());
    }

    public function testTheGuardMessageDoesNotOfferTheRuntimeSwitchAsAWayOut(): void
    {
        self::assertStringNotContainsString('switch the chain off at runtime', SealActivation::UNSIGNED_IN_PRODUCTION);
        self::assertStringContainsString('does not lift this guard', SealActivation::UNSIGNED_IN_PRODUCTION);
        self::assertStringContainsString('allow_unsigned', SealActivation::UNSIGNED_IN_PRODUCTION);
    }

    /** ZES-AK-M1: inactive, unsigned, production, empty seal table: erasure writes nothing and never throws. */
    public function testUnsignedInactiveChainErasesWhenNothingWouldBeWritten(): void
    {
        $this->boot(['active' => false, 'signing' => ['allow_unsigned' => false]]);
        $alice = $this->user('alice');
        $ids   = $this->log(1, $alice);

        self::assertSame(0, $this->sealer()->seal()->sealed);
        self::assertTrue($this->verifier()->verify()->ok);
        self::assertNull($this->checkpoints()->checkpoint('x'));
        self::assertSame(0, $this->redactor()->redact($ids));
        self::assertSame(0, $this->redactor()->redactInvolving((int) $alice->id));
        self::assertSame(0, $this->sealCount());
    }

    /** ZES-AK-M1: inactive, unsigned, production, a sealed row to mark: the redaction entry is refused, nothing kept. */
    public function testUnsignedInactiveChainRefusesARedactionThatWouldWriteAnEntry(): void
    {
        $this->boot(['active' => false, 'signing' => ['allow_unsigned' => false]]);
        $alice = $this->user('alice');
        $ids   = $this->log(2, $alice);
        self::assertSame(2, $this->dbalSealer()->seal()->sealed);
        self::assertSame(0, $this->redactor()->redact([999]), 'No sealed row matches: nothing to write, no guard.');

        foreach ([
            fn (): int => $this->redactor()->redact([$ids[0]]),
            fn (): int => $this->redactor()->redactInvolving((int) $alice->id),
        ] as $call) {
            try {
                $call();
                self::fail('SealNotReadyException expected');
            } catch (SealNotReadyException $e) {
                self::assertSame(SealActivation::UNSIGNED_IN_PRODUCTION, $e->getMessage());
            }
        }

        self::assertSame(['row', 'row'], $this->kinds());
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM nowo_audit_seal WHERE redacted_at IS NOT NULL OR row_salt IS NULL'));
    }

    public function testUnsignedChainRunsInDebugAndSignedChainRunsInProduction(): void
    {
        $this->boot(['signing' => ['allow_unsigned' => false]], true);
        $this->log(2, $this->user('alice'));
        self::assertSame(2, $this->sealer()->seal()->sealed);
        self::assertTrue($this->verifier()->verify(1)->ok);
        $this->kernel->shutdown();

        $this->boot(['signing' => ['algorithm' => 'hmac-sha256', 'key' => str_repeat('k', 32), 'allow_unsigned' => false]]);
        $this->log(2, $this->user('bob'));
        self::assertSame(2, $this->sealer()->seal()->sealed);
        self::assertTrue($this->verifier()->verify(1)->ok);
        self::assertNotNull($this->anchor()->anchor()->signature);
    }

    /** The same DBAL services behind a switch that is off, as a worker reading `sealing.active=0` would see them. */
    private function inactiveChain(): SwitchableAuditChain
    {
        $container = $this->kernel->getContainer();
        $sealer    = $container->get('test.seal.dbal.sealer');
        $verifier  = $container->get('test.seal.dbal.verifier');
        $writer    = $container->get('test.seal.dbal.checkpoints');
        $redactor  = $container->get('test.seal.dbal.redactor');
        $reader    = $container->get('test.seal.dbal.reader');
        $anchor    = $container->get('test.seal.dbal.anchor');
        self::assertInstanceOf(AuditSealerInterface::class, $sealer);
        self::assertInstanceOf(AuditChainVerifierInterface::class, $verifier);
        self::assertInstanceOf(AuditCheckpointWriterInterface::class, $writer);
        self::assertInstanceOf(AuditRedactorInterface::class, $redactor);
        self::assertInstanceOf(AuditChainReaderInterface::class, $reader);
        self::assertTrue($reader->enabled());
        self::assertInstanceOf(AuditChainAnchorInterface::class, $anchor);

        return new SwitchableAuditChain(new SealActivation(false, false, false, true), $sealer, $verifier, $writer, $redactor, $reader, $anchor);
    }

    /** The DBAL sealer behind the switch (no production guard of its own). */
    private function dbalSealer(): AuditSealerInterface
    {
        $sealer = $this->kernel->getContainer()->get('test.seal.dbal.sealer');
        self::assertInstanceOf(AuditSealerInterface::class, $sealer);

        return $sealer;
    }

    private function sealCount(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM nowo_audit_seal');
    }

    /**
     * @return list<string>
     */
    private function kinds(): array
    {
        /** @var list<string> $kinds */
        $kinds = $this->connection->fetchFirstColumn('SELECT kind FROM nowo_audit_seal ORDER BY chain_seq');

        return $kinds;
    }
}

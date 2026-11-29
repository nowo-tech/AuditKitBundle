<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Tests\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\AuditKitBundle\Seal\AuditChainAnchorInterface;
use Nowo\AuditKitBundle\Seal\AuditChainReaderInterface;
use Nowo\AuditKitBundle\Seal\AuditChainVerifierInterface;
use Nowo\AuditKitBundle\Seal\AuditCheckpointWriterInterface;
use Nowo\AuditKitBundle\Seal\AuditRedactorInterface;
use Nowo\AuditKitBundle\Seal\AuditSealerInterface;
use Nowo\AuditKitBundle\Seal\SealActivation;
use Nowo\AuditKitBundle\Seal\SwitchableAuditChain;
use Nowo\AuditKitBundle\Tests\Integration\Kernel\Entity\KernelActionLog;
use Nowo\AuditKitBundle\Tests\Integration\Kernel\Entity\KernelUser;
use Nowo\AuditKitBundle\Tests\Integration\Seal\SealTestKernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

use function getenv;
use function is_string;

/**
 * REQ-RUNTIME-003: the hash chain on a real database (MySQL 8.4, MariaDB 11.4, PostgreSQL 16; CI job "Databases").
 * An eraser that holds a log row (open transaction rewriting its personal fields) never gets that row sealed with its
 * old values: the sealer's locking read skips it (`FOR UPDATE SKIP LOCKED`) and seals it on a later run, after the
 * eraser committed. Canonical values (datetimes, JSON, ids) verify on each platform.
 */
final class SealEraserRaceDbTest extends TestCase
{
    private SealTestKernel $kernel;

    private EntityManagerInterface $em;

    private Connection $other;

    protected function tearDown(): void
    {
        if (isset($this->other)) {
            if ($this->other->isTransactionActive()) {
                $this->other->rollBack();
            }
            $this->other->close();
        }
        if (isset($this->kernel)) {
            $this->kernel->shutdown();
        }
    }

    public function testARowHeldByAnEraserIsSealedAfterItCommits(): void
    {
        $this->boot();
        $alice = new KernelUser('alice@example.com');
        $this->em->persist($alice);
        $this->em->flush();
        $ids = [];
        foreach (['10.0.0.1', '10.0.0.2'] as $ip) {
            $row = (new KernelActionLog())->setAction('item.saved')->setActor($alice)->setIpAddress($ip)
                ->setContext(['ip' => $ip, 'list' => [3, 1]])->setChanges(['title' => ['old' => 'a', 'new' => 'b']]);
            $this->em->persist($row);
            $this->em->flush();
            $ids[] = (int) $row->getId();
        }

        $this->other->beginTransaction();
        $this->other->executeStatement("UPDATE kernel_action_log SET ip_address = NULL, context = '[]' WHERE id = ?", [$ids[0]]);

        $first = $this->sealer()->seal();
        self::assertSame(1, $first->sealed);
        self::assertNull($this->reader()->sealOf($ids[0]));
        self::assertNotNull($this->reader()->sealOf($ids[1]));

        $this->other->commit();
        self::assertSame(0, $this->redactor()->redact([$ids[0]]));
        self::assertSame(1, $this->sealer()->seal()->sealed);
        self::assertSame(2, $this->reader()->sealOf($ids[0])?->chainSeq);

        $verification = $this->verifier()->verify(1);
        self::assertTrue($verification->ok, (string) json_encode($verification->toArray()));
        self::assertSame(2, $verification->rowsChecked);

        // Editing a sealed column on the real database is named.
        $this->other->executeStatement("UPDATE kernel_action_log SET action = 'tampered' WHERE id = ?", [$ids[1]]);
        self::assertSame(1, $this->verifier()->verify(1)->firstBroken?->chainSeq);
    }

    /**
     * ZES-AK-L2, mixed fleet on a real database: a web worker with `sealing.active` false purges a sealed row (recorded
     * by a checkpoint under the seal lock) while the cron with `active` true keeps sealing; the chain verifies.
     */
    public function testAnInactivePurgeAndAnActiveSealerShareTheChain(): void
    {
        $this->boot();
        $alice = new KernelUser('alice@example.com');
        $this->em->persist($alice);
        $this->em->flush();
        $ids = [];
        for ($i = 0; $i < 4; ++$i) {
            $row = (new KernelActionLog())->setAction('item.saved')->setActor($alice)->setIpAddress('10.0.1.' . $i)->setContext(['n' => $i]);
            $this->em->persist($row);
            $this->em->flush();
            $ids[] = (int) $row->getId();
            if ($i === 1) {
                self::assertSame(2, $this->sealer()->seal()->sealed);
            }
        }

        $checkpoint = $this->inactiveChain()->checkpoint('retention_purge', null, fn (): int => (int) $this->other->executeStatement('DELETE FROM kernel_action_log WHERE id IN (?, ?)', [$ids[0], $ids[2]]));
        self::assertNotNull($checkpoint);
        self::assertSame(1, $checkpoint->prunedCount);

        self::assertSame(1, $this->sealer()->seal()->sealed);
        $verification = $this->verifier()->verify(1);
        self::assertTrue($verification->ok, (string) json_encode($verification->toArray()));
        self::assertSame(4, $verification->headSeq);
    }

    /** The DBAL services behind a switch that is off, as a worker reading `sealing.active=0` would see them. */
    private function inactiveChain(): SwitchableAuditChain
    {
        $container = $this->kernel->getContainer();
        $services  = [];
        foreach (['sealer', 'verifier', 'checkpoints', 'redactor', 'reader', 'anchor'] as $name) {
            $services[$name] = $container->get('test.seal.dbal.' . $name);
        }
        self::assertInstanceOf(AuditSealerInterface::class, $services['sealer']);
        self::assertInstanceOf(AuditChainVerifierInterface::class, $services['verifier']);
        self::assertInstanceOf(AuditCheckpointWriterInterface::class, $services['checkpoints']);
        self::assertInstanceOf(AuditRedactorInterface::class, $services['redactor']);
        self::assertInstanceOf(AuditChainReaderInterface::class, $services['reader']);
        self::assertInstanceOf(AuditChainAnchorInterface::class, $services['anchor']);

        return new SwitchableAuditChain(new SealActivation(false, false, false, true), $services['sealer'], $services['verifier'], $services['checkpoints'], $services['redactor'], $services['reader'], $services['anchor']);
    }

    private function boot(): void
    {
        $url = getenv('AUDIT_KIT_TEST_DATABASE_URL');
        if (!is_string($url) || $url === '') {
            $this->markTestSkipped('Set AUDIT_KIT_TEST_DATABASE_URL to run the real-database tests.');
        }

        (new Filesystem())->remove(sys_get_temp_dir() . '/nowo-audit-kit-seal-kernel');
        $this->kernel = new SealTestKernel([], true, $url);
        $this->kernel->boot();

        $em = $this->kernel->getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $this->em = $em;
        $schema   = new SchemaTool($em);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        $schema->dropSchema($metadata);
        $schema->createSchema($metadata);

        $this->other = DriverManager::getConnection($em->getConnection()->getParams());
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
}

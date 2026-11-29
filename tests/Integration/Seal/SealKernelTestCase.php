<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Tests\Integration\Seal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\AuditKitBundle\Seal\AuditChainAnchorInterface;
use Nowo\AuditKitBundle\Seal\AuditChainReaderInterface;
use Nowo\AuditKitBundle\Seal\AuditChainVerifierInterface;
use Nowo\AuditKitBundle\Seal\AuditCheckpointWriterInterface;
use Nowo\AuditKitBundle\Seal\AuditRedactorInterface;
use Nowo\AuditKitBundle\Seal\AuditSealerInterface;
use Nowo\AuditKitBundle\Tests\Integration\Kernel\Entity\KernelActionLog;
use Nowo\AuditKitBundle\Tests\Integration\Kernel\Entity\KernelUser;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

/**
 * Shared set-up of the hash chain kernel tests: a {@see SealTestKernel} on in-memory SQLite, schema, users, rows and
 * the chain ports.
 */
abstract class SealKernelTestCase extends TestCase
{
    protected SealTestKernel $kernel;

    protected EntityManagerInterface $em;

    protected Connection $connection;

    protected function tearDown(): void
    {
        if (isset($this->kernel)) {
            $this->kernel->shutdown();
        }
    }

    /**
     * @param array<string, mixed> $sealing
     * @param bool $debug kernel.debug
     * @param array<string, string> $parameters container parameters a host defines
     */
    protected function boot(array $sealing = [], bool $debug = false, array $parameters = []): void
    {
        (new Filesystem())->remove(sys_get_temp_dir() . '/nowo-audit-kit-seal-kernel');
        $this->kernel = new SealTestKernel($sealing, true, null, $debug, $parameters);
        $this->kernel->boot();

        $em = $this->kernel->getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $this->em         = $em;
        $this->connection = $em->getConnection();
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
    }

    protected function user(string $name): KernelUser
    {
        $user = new KernelUser($name);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    /**
     * @return list<int>
     */
    protected function log(int $count, KernelUser $actor, string $action = 'item.saved'): array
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

    protected function bulkInsert(int $count): void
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

    protected function faults(): SealFaults
    {
        $faults = $this->kernel->getContainer()->get(SealFaults::class);
        self::assertInstanceOf(SealFaults::class, $faults);

        return $faults;
    }

    protected function holdSealLock(): LockInterface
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
    protected function events(): array
    {
        $recorder = $this->kernel->getContainer()->get(SealEventRecorder::class);
        self::assertInstanceOf(SealEventRecorder::class, $recorder);

        return $recorder->events;
    }

    protected function application(): Application
    {
        $application = new Application($this->kernel);
        $application->setAutoExit(false);

        return $application;
    }

    protected function sealer(): AuditSealerInterface
    {
        $service = $this->kernel->getContainer()->get('test.seal.sealer');
        self::assertInstanceOf(AuditSealerInterface::class, $service);

        return $service;
    }

    protected function verifier(): AuditChainVerifierInterface
    {
        $service = $this->kernel->getContainer()->get('test.seal.verifier');
        self::assertInstanceOf(AuditChainVerifierInterface::class, $service);

        return $service;
    }

    protected function checkpoints(): AuditCheckpointWriterInterface
    {
        $service = $this->kernel->getContainer()->get('test.seal.checkpoints');
        self::assertInstanceOf(AuditCheckpointWriterInterface::class, $service);

        return $service;
    }

    protected function redactor(): AuditRedactorInterface
    {
        $service = $this->kernel->getContainer()->get('test.seal.redactor');
        self::assertInstanceOf(AuditRedactorInterface::class, $service);

        return $service;
    }

    protected function reader(): AuditChainReaderInterface
    {
        $service = $this->kernel->getContainer()->get('test.seal.reader');
        self::assertInstanceOf(AuditChainReaderInterface::class, $service);

        return $service;
    }

    protected function anchor(): AuditChainAnchorInterface
    {
        $service = $this->kernel->getContainer()->get('test.seal.anchor');
        self::assertInstanceOf(AuditChainAnchorInterface::class, $service);

        return $service;
    }
}
